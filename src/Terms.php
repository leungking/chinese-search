<?php

namespace Hooey\ChineseSearch;

/**
 * Query term expansion.
 *
 * A query splits on whitespace into terms (AND between terms).
 * Each term becomes a group of alternatives (OR inside a group):
 *  - the term as typed, always;
 *  - Traditional Chinese terms also match their Simplified form
 *    (local OpenCC tw2sp, nothing leaves the server), so searching
 *    the Traditional form finds posts written in Simplified;
 *  - English terms also match their Chinese translation (same
 *    engines / switches / priority as the site-translate extension
 *    settings, cached on disk), so searching "parking" finds the
 *    Chinese word for it.
 *
 * Settings (admin page): traditional_enabled, english_enabled,
 * max_terms. All default on / 8.
 */
trait Terms
{
    /**
     * @return string[][] groups of escaped LIKE patterns (no % around)
     */
    protected function termGroups(string $value): array
    {
        $parts = preg_split('/[\s\x{3000}]+/u', trim($value)) ?: [];
        $parts = array_values(array_filter($parts, fn ($p) => $p !== ''));

        $max = (int) $this->setting('max_terms', '8');
        $max = max(1, min(16, $max ?: 8));
        $parts = array_slice($parts, 0, $max);

        if ($parts === []) {
            return [];
        }

        $simplified = $this->enabled('traditional_enabled')
            ? $this->toSimplified($parts)
            : [];
        $translated = $this->enabled('english_enabled')
            ? $this->englishToChinese($parts)
            : [];

        $groups = [];
        foreach ($parts as $i => $part) {
            $alts = [$part];
            $candidates = array_merge(
                [$simplified[$i] ?? null],
                $translated[$i] ?? []
            );
            foreach ($candidates as $alt) {
                if ($alt !== null && $alt !== '' && $alt !== $part && !in_array($alt, $alts, true)) {
                    $alts[] = $alt;
                }
            }
            $groups[] = array_map(fn ($a) => addcslashes($a, '\\%_'), $alts);
        }

        return $groups;
    }

    private function setting(string $key, string $default = ''): string
    {
        $v = $this->settings->get('leungking-chinese-search.'.$key);

        return $v === null ? $default : trim((string) $v);
    }

    private function enabled(string $key): bool
    {
        // Default on: only an explicit saved '0' disables.
        return $this->setting($key, '1') !== '0';
    }

    /**
     * Traditional -> Simplified for terms containing Han characters,
     * one OpenCC process for the whole query.
     *
     * @param string[] $parts
     * @return array<int, string|null> index => simplified (null = same/none)
     */
    private function toSimplified(array $parts): array
    {
        $idx = [];
        foreach ($parts as $i => $part) {
            if (preg_match('/\p{Han}/u', $part)) {
                $idx[] = $i;
            }
        }
        if ($idx === []) {
            return [];
        }

        $proc = @proc_open(
            ['opencc', '-c', 'tw2sp.json'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($proc)) {
            return [];
        }
        fwrite($pipes[0], implode("\n", array_map(fn ($i) => $parts[$i], $idx)));
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        if ($out === false) {
            return [];
        }

        $lines = explode("\n", trim($out));
        $result = [];
        foreach ($idx as $n => $i) {
            $line = trim($lines[$n] ?? '');
            $result[$i] = ($line !== '' && $line !== $parts[$i]) ? $line : null;
        }

        return $result;
    }

    /**
     * English -> Chinese for plain English word terms, via the
     * engines configured in the site-translate admin page (same
     * switches and priority; defaults Google > LibreTranslate >
     * MyMemory). Results are cached in storage so repeat searches
     * never hit an engine twice. Any engine failure just means the
     * original term is searched alone: search never breaks.
     *
     * Every enabled engine's translation is kept as an alternative:
     * engines disagree on single words (one may give a Traditional
     * or off-context word), and any alternative matching is enough.
     * Translations are also run through OpenCC so a Traditional
     * result still matches Simplified posts.
     *
     * @param string[] $parts
     * @return array<int, string[]>
     */
    private function englishToChinese(array $parts): array
    {
        $idx = [];
        foreach ($parts as $i => $part) {
            if (preg_match("/^[A-Za-z][A-Za-z'-]{1,30}$/", $part)) {
                $idx[$i] = strtolower($part);
            }
        }
        if ($idx === []) {
            return [];
        }

        $cache = $this->searchCache();
        $result = [];
        $dirty = false;
        foreach ($idx as $i => $word) {
            if (array_key_exists($word, $cache)) {
                $result[$i] = $cache[$word];
                continue;
            }
            $zh = $this->translateWord($word);
            // Cache hits and misses alike (miss = []) so a word no
            // engine can translate is not retried every search.
            $cache[$word] = $zh;
            $dirty = true;
            $result[$i] = $zh;
        }
        if ($dirty) {
            $this->saveSearchCache($cache);
        }

        return $result;
    }

    private function cacheFile(): ?string
    {
        if (!isset($this->paths) || !$this->paths) {
            return null;
        }
        $dir = $this->paths->storage.'/translate-cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return $dir.'/search-en-v2.json';
    }

    /** @return array<string, string[]> */
    private function searchCache(): array
    {
        $file = $this->cacheFile();
        if (!$file || !is_file($file)) {
            return [];
        }
        $data = @json_decode((string) @file_get_contents($file), true);

        return is_array($data) ? $data : [];
    }

    private function saveSearchCache(array $cache): void
    {
        $file = $this->cacheFile();
        if (!$file) {
            return;
        }
        if (count($cache) > 2000) {
            $cache = array_slice($cache, -2000, null, true);
        }
        @file_put_contents($file, json_encode($cache, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    /** @return string[] distinct translations from all enabled engines */
    private function translateWord(string $word): array
    {
        $st = fn ($k) => trim((string) ($this->settings->get('leungking-site-translate.'.$k) ?? ''));
        $on = function ($id, $configured) use ($st) {
            $v = $st($id.'_enabled');

            return $v === '' ? $configured : $v === '1';
        };
        $prio = function ($id, $default) use ($st) {
            $n = (int) $st($id.'_priority');

            return ($n >= 1 && $n <= 3) ? $n : $default;
        };

        $engines = [
            ['prio' => $prio('google', 1), 'on' => $on('google', true),
             'fn' => fn () => $this->viaGoogle($word)],
            ['prio' => $prio('libretranslate', 2), 'on' => $on('libretranslate', $st('libretranslate_url') !== ''),
             'fn' => fn () => $this->viaLibre($word, $st)],
            ['prio' => $prio('mymemory', 3), 'on' => $on('mymemory', true),
             'fn' => fn () => $this->viaMyMemory($word, $st)],
        ];
        usort($engines, fn ($a, $b) => $a['prio'] <=> $b['prio']);

        $found = [];
        foreach ($engines as $engine) {
            if (!$engine['on']) {
                continue;
            }
            try {
                $zh = ($engine['fn'])();
            } catch (\Throwable $e) {
                $zh = null;
            }
            $zh = $this->cleanTranslation($zh);
            if ($zh !== null && !in_array($zh, $found, true)) {
                $found[] = $zh;
            }
        }

        // A Traditional result must also match Simplified posts.
        if ($found !== [] && $this->enabled('traditional_enabled')) {
            foreach ($this->toSimplified($found) as $simp) {
                if ($simp !== null && !in_array($simp, $found, true)) {
                    $found[] = $simp;
                }
            }
        }

        return $found;
    }

    private function cleanTranslation(?string $zh): ?string
    {
        if ($zh === null) {
            return null;
        }
        // Keep Han / alphanumerics only: a search term, not a sentence.
        $zh = preg_replace('/[^\p{Han}A-Za-z0-9]/u', '', trim($zh)) ?? '';
        if ($zh === '' || !preg_match('/\p{Han}/u', $zh) || mb_strlen($zh) > 20) {
            return null;
        }

        return $zh;
    }

    private function httpGet(string $url, int $timeout): ?string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120 Safari/537.36',
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return ($code === 200 && $body) ? $body : null;
    }

    private function viaGoogle(string $word): ?string
    {
        $body = $this->httpGet(
            'https://translate.googleapis.com/translate_a/single?client=at&sl=en&tl=zh-CN&dt=t&q='.urlencode($word),
            4
        );
        $data = $body ? json_decode($body, true) : null;
        if (!isset($data[0]) || !is_array($data[0])) {
            return null;
        }
        $out = '';
        foreach ($data[0] as $seg) {
            if (isset($seg[0])) {
                $out .= $seg[0];
            }
        }

        return $out !== '' ? $out : null;
    }

    private function viaLibre(string $word, callable $st): ?string
    {
        $url = $st('libretranslate_url');
        if ($url === '') {
            return null;
        }
        $payload = ['q' => $word, 'source' => 'en', 'target' => 'zh', 'format' => 'text'];
        $key = $st('libretranslate_key');
        if ($key !== '') {
            $payload['api_key'] = $key;
        }
        $ch = curl_init(rtrim($url, '/').'/translate');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload),
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $data = ($code === 200 && $body) ? json_decode($body, true) : null;

        return !empty($data['translatedText']) ? trim($data['translatedText']) : null;
    }

    private function viaMyMemory(string $word, callable $st): ?string
    {
        $url = 'https://api.mymemory.translated.net/get?q='.urlencode($word).'&langpair=en|zh-CN';
        $email = $st('mymemory_email');
        if ($email !== '') {
            $url .= '&de='.urlencode($email);
        }
        $body = $this->httpGet($url, 4);
        $data = $body ? json_decode($body, true) : null;
        $text = $data['responseData']['translatedText'] ?? null;
        if ($text && (string) ($data['responseStatus'] ?? '') === '200'
            && empty($data['quotaFinished'])
            && !preg_match('/MYMEMORY WARNING|INVALID|QUERY LENGTH LIMIT/i', $text)) {
            // Dictionary-style answers list several glosses; the
            // first is the usable search term.
            $first = trim(explode(',', str_replace('，', ',', $text))[0]);
            $first = preg_replace('/^[a-z]+\.\s*/', '', $first);

            return $first !== '' ? $first : null;
        }

        return null;
    }
}
