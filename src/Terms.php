<?php

namespace Hooey\ChineseSearch;

trait Terms
{
    /**
     * Split a query into terms. Whitespace (incl. full-width space)
     * separates terms; every term must match (AND). A single term
     * behaves exactly like core search_cjk_mode substring search.
     *
     * @return string[] escaped LIKE patterns (without surrounding %)
     */
    protected function terms(string $value): array
    {
        $parts = preg_split('/[\s\x{3000}]+/u', trim($value)) ?: [];

        $terms = [];
        foreach ($parts as $part) {
            if ($part !== '') {
                $terms[] = addcslashes($part, '\\%_');
            }
        }

        return array_slice($terms, 0, 8);
    }
}
