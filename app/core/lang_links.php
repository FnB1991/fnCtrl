<?php

declare(strict_types=1);
/** language link attributes for screen readers (lang, hreflang, full name, current). */
if (!function_exists('lang_link_attrs')) {
    function lang_link_attrs(string $code, string $current): string
    {
        $names = ['en' => 'English','pt' => 'Português','nl' => 'Nederlands'];
        return ' lang="'.h($code).'" hreflang="'.h($code).'" aria-label="'.h($names[$code] ?? strtoupper($code)).'"'.($code === $current ? ' aria-current="true"' : '');
    }
}
