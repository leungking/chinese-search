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
        // Hard cap on total query length: expansion work (OpenCC,
        // engine calls, LIKE groups) must stay bounded no matter
        // what a guest types.
        $value = mb_substr(trim($value), 0, 100);
        $parts = preg_split('/[\s\x{3000}]+/u', $value) ?: [];
        $parts = array_values(array_filter($parts, fn ($p) => $p !== ''));
        $parts = array_map(fn ($p) => mb_substr($p, 0, 50), $parts);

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
        // Bounded wait: a hung OpenCC must not occupy the worker.
        stream_set_blocking($pipes[0], false);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $in = implode("\n", array_map(fn ($i) => $parts[$i], $idx));
        $out = '';
        $inOpen = true;
        $deadline = microtime(true) + 2.0;
        while (true) {
            if (microtime(true) >= $deadline) {
                proc_terminate($proc);
                foreach ($pipes as $p) {
                    if (is_resource($p)) {
                        fclose($p);
                    }
                }
                proc_close($proc);

                return [];
            }
            $read = [$pipes[1], $pipes[2]];
            $write = $inOpen ? [$pipes[0]] : [];
            $except = null;
            if (@stream_select($read, $write, $except, 0, 200000) === false) {
                break;
            }
            foreach ($write as $w) {
                $written = @fwrite($w, $in);
                if ($written === false || $written === 0) {
                    fclose($pipes[0]);
                    $inOpen = false;
                } else {
                    $in = substr($in, $written);
                    if ($in === '') {
                        fclose($pipes[0]);
                        $inOpen = false;
                    }
                }
            }
            foreach ($read as $r) {
                $chunk = stream_get_contents($r);
                if ($r === $pipes[1] && $chunk !== false) {
                    $out .= $chunk;
                }
            }
            if (!$inOpen && feof($pipes[1])) {
                break;
            }
        }
        foreach ($pipes as $p) {
            if (is_resource($p)) {
                fclose($p);
            }
        }
        proc_close($proc);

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
     * The first engine (by priority) that returns a usable word
     * wins and the rest are not called: querying every engine for
     * every word made a multi-word English search take ~100s. A
     * Traditional result is accepted too, because it is also run
     * through OpenCC so it matches Simplified posts. The whole
     * expansion shares a 6-second budget, and uncached lookups are
     * rate-limited per IP; words skipped for budget/rate reasons
     * are not cached as misses.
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

        $deadline = microtime(true) + 6.0;
        $cache = $this->searchCache();
        $result = [];
        $newEntries = [];
        foreach ($idx as $i => $word) {
            if (array_key_exists($word, $cache)) {
                $result[$i] = $cache[$word];
                continue;
            }
            if (microtime(true) >= $deadline || !$this->searchRateLimitOk()) {
                // Budget/rate exhausted: search the original term
                // alone, and do not poison the cache with a miss.
                $result[$i] = [];
                continue;
            }
            $timedOut = false;
            $zh = $this->translateWord($word, $deadline, $timedOut);
            if (!$timedOut) {
                // Cache hits and genuine misses alike (miss = []) so
                // a word no engine can translate is not retried
                // every search.
                $newEntries[$word] = $zh;
            }
            $result[$i] = $zh;
        }
        if ($newEntries !== []) {
            $this->saveSearchCache($newEntries);
        }

        return $result;
    }

    /**
     * Per-IP limit on uncached English lookups (30/minute), atomic
     * under flock. Cached words never count against it.
     */
    private function searchRateLimitOk(): bool
    {
        $file = $this->cacheFile();
        if (!$file) {
            return true;
        }
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $rlFile = dirname($file).'/rl-search-'.hash('sha256', (string) $ip).'.json';
        $fh = @fopen($rlFile, 'c+');
        if (!$fh) {
            return true;
        }
        try {
            flock($fh, LOCK_EX);
            $now = time();
            $rl = json_decode((string) stream_get_contents($fh), true) ?: [];
            $rl = array_values(array_filter(is_array($rl) ? $rl : [], fn ($ts) => is_numeric($ts) && $ts > $now - 60));
            if (count($rl) >= 30) {
                return false;
            }
            $rl[] = $now;
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($rl));
            fflush($fh);

            return true;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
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
        if (!is_array($data)) {
            return [];
        }
        // Validate shape: a corrupt/poisoned file must not break
        // search or smuggle non-string alternatives into LIKEs.
        $clean = [];
        foreach ($data as $word => $alts) {
            if (!is_string($word) || !is_array($alts)) {
                continue;
            }
            $clean[$word] = array_values(array_filter(
                $alts,
                fn ($a) => is_string($a) && $a !== '' && mb_strlen($a) <= 20
            ));
        }

        return $clean;
    }

    /**
     * Merge new entries into the cache file atomically: flock,
     * re-read (so concurrent searches do not lose each other's
     * entries), cap entry count and file size (oldest evicted),
     * write to a temp file and rename over the original.
     *
     * @param array<string, string[]> $newEntries
     */
    private function saveSearchCache(array $newEntries): void
    {
        $file = $this->cacheFile();
        if (!$file) {
            return;
        }
        $lock = @fopen($file.'.lock', 'c');
        if ($lock) {
            flock($lock, LOCK_EX);
        }
        try {
            $cache = $this->searchCache();
            foreach ($newEntries as $word => $alts) {
                unset($cache[$word]); // refresh recency
                $cache[$word] = $alts;
            }
            if (count($cache) > 2000) {
                $cache = array_slice($cache, -2000, null, true);
            }
            $json = json_encode($cache, JSON_UNESCAPED_UNICODE);
            while ($json !== false && strlen($json) > 512 * 1024 && count($cache) > 100) {
                $cache = array_slice($cache, (int) (count($cache) * 0.1) + 1, null, true);
                $json = json_encode($cache, JSON_UNESCAPED_UNICODE);
            }
            if ($json === false) {
                return;
            }
            $tmp = $file.'.tmp'.getmypid();
            if (@file_put_contents($tmp, $json) !== false) {
                @rename($tmp, $file);
            }
            @unlink($tmp);
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * First usable translation wins (engines in priority order);
     * later engines are not called. $timedOut is set when the
     * shared budget ran out, so the caller does not cache a miss.
     *
     * @return string[]
     */
    private function translateWord(string $word, float $deadline, bool &$timedOut): array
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
             'fn' => fn () => $this->viaGoogle($word, $deadline)],
            ['prio' => $prio('libretranslate', 2), 'on' => $on('libretranslate', $st('libretranslate_url') !== ''),
             'fn' => fn () => $this->viaLibre($word, $st, $deadline)],
            ['prio' => $prio('mymemory', 3), 'on' => $on('mymemory', true),
             'fn' => fn () => $this->viaMyMemory($word, $st, $deadline)],
        ];
        usort($engines, fn ($a, $b) => $a['prio'] <=> $b['prio']);

        $found = [];
        foreach ($engines as $engine) {
            if (!$engine['on']) {
                continue;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                break;
            }
            try {
                $zh = ($engine['fn'])();
            } catch (\Throwable $e) {
                $zh = null;
            }
            $zh = $this->cleanTranslation($zh);
            if ($zh !== null) {
                // Accept immediately, even if Traditional: the
                // Simplified form is added below, so e.g. a
                // Traditional result for "parking" still matches
                // Simplified posts. No need to ask other engines.
                $found[] = $zh;
                break;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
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

    /** Seconds left for one engine call: 3s cap, budget-bound. */
    private function engineTimeout(float $deadline): float
    {
        return min(3.0, $deadline - microtime(true));
    }

    private function httpGet(string $url, float $deadline): ?string
    {
        $timeout = $this->engineTimeout($deadline);
        if ($timeout < 0.25) {
            return null;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => (int) ($timeout * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) (min(2.0, $timeout) * 1000),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120 Safari/537.36',
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return ($code === 200 && $body) ? $body : null;
    }

    private function viaGoogle(string $word, float $deadline): ?string
    {
        $body = $this->httpGet(
            'https://translate.googleapis.com/translate_a/single?client=at&sl=en&tl=zh-CN&dt=t&q='.urlencode($word),
            $deadline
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

    /**
     * SSRF guard for the admin-configured LibreTranslate URL (same
     * rules as site-translate): http/https only, metadata and
     * link-local addresses blocked, loopback explicitly allowed
     * (production runs http://127.0.0.1:5000).
     */
    private function libreUrlAllowed(string $url): bool
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === ''
            || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        if (in_array($host, ['metadata.google.internal', 'metadata', 'instance-data'], true)) {
            return false;
        }
        $blockedIp = function (string $ip): bool {
            if (str_contains($ip, ':')) {
                $bin = @inet_pton($ip);
                if ($bin === false) {
                    return true;
                }
                if (ord($bin[0]) === 0xfe && (ord($bin[1]) & 0xc0) === 0x80) {
                    return true; // fe80::/10
                }

                return $bin === inet_pton('fd00:ec2::254');
            }
            $long = ip2long($ip);
            if ($long === false) {
                return true;
            }

            return ($long & 0xffff0000) === ip2long('169.254.0.0')
                || $ip === '100.100.100.200';
        };
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return !$blockedIp($host);
        }
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return true;
        }
        $ips = @gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $rec) {
            if (!empty($rec['ipv6'])) {
                $ips[] = $rec['ipv6'];
            }
        }
        foreach ($ips as $ip) {
            if ($blockedIp($ip)) {
                return false;
            }
        }

        return true;
    }

    private function viaLibre(string $word, callable $st, float $deadline): ?string
    {
        $url = $st('libretranslate_url');
        $timeout = $this->engineTimeout($deadline);
        if ($url === '' || $timeout < 0.25 || !$this->libreUrlAllowed($url)) {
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
            CURLOPT_TIMEOUT_MS => (int) ($timeout * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) (min(2.0, $timeout) * 1000),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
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

    private function viaMyMemory(string $word, callable $st, float $deadline): ?string
    {
        $url = 'https://api.mymemory.translated.net/get?q='.urlencode($word).'&langpair=en|zh-CN';
        $email = $st('mymemory_email');
        if ($email !== '') {
            $url .= '&de='.urlencode($email);
        }
        $body = $this->httpGet($url, $deadline);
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
