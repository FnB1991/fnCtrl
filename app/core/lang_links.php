<?php

declare(strict_types=1);
/** language link attributes for screen readers (lang, hreflang, full name, current). */
if (!function_exists('lang_link_attrs')) {
    function lang_link_attrs(string $code, string $current): string
    {
        $names = ['en' => 'English','pt' => 'Português','nl' => 'Nederlands'];
        return ' lang="'.h($code).'" hreflang="'.h($code).'" aria-label="'.h(strtoupper($code).' – '.($names[$code] ?? strtoupper($code))).'"'.($code === $current ? ' aria-current="true"' : '');
    }
}
/** One of the shipped interface languages ('en', 'pt', 'nl'); anything else becomes 'en'. Safe to use in a file path. */
if (!function_exists('lang_code')) {
    function lang_code(mixed $value): string
    {
        return match ($value) {
            'pt' => 'pt',
            'nl' => 'nl',
            default => 'en',
        };
    }
}
