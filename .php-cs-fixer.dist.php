<?php
declare(strict_types=1);

/*
 * CQ-01: PSR-12 layout for fnCtrl's own PHP code (bundled libraries in app/Lib are left as shipped).
 * Check only (CI):   php php-cs-fixer.phar check --diff
 * Apply:             php php-cs-fixer.phar fix
 * Layout only: no rule here changes behaviour (no strict-types insertion, no risky fixers).
 */
$finder = PhpCsFixer\Finder::create()
    ->in(__DIR__)
    ->exclude(['app/Lib', 'vendor', 'storage', 'node_modules'])
    ->name('*.php')
    ->ignoreDotFiles(false)
    ->notPath('.php-cs-fixer.dist.php');

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(false)
    ->setRules(['@PSR12' => true])
    ->setFinder($finder)
    ->setCacheFile(__DIR__ . '/storage/php-cs-fixer.cache');
