<?php

declare(strict_types=1);

use PhpCsFixer\Fixer\ClassNotation\NoBlankLinesAfterClassOpeningFixer;
use PhpCsFixer\Fixer\FunctionNotation\FunctionDeclarationFixer;
use PhpCsFixer\Fixer\FunctionNotation\MethodArgumentSpaceFixer;
use PhpCsFixer\Fixer\Import\OrderedImportsFixer;
use PhpCsFixer\Fixer\Operator\BinaryOperatorSpacesFixer;
use PhpCsFixer\Fixer\Operator\ConcatSpaceFixer;
use PhpCsFixer\Fixer\Operator\NewWithParenthesesFixer;
use PhpCsFixer\Fixer\Whitespace\NoExtraBlankLinesFixer;
use PhpCsFixer\Fixer\Whitespace\StatementIndentationFixer;
use Symplify\EasyCodingStandard\Config\ECSConfig;

return ECSConfig::configure()
    ->withPaths([
        __DIR__ . '/bin',
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->withSkip([
        // not followed in the code yet
        BinaryOperatorSpacesFixer::class,
        ConcatSpaceFixer::class,
        MethodArgumentSpaceFixer::class,
        NewWithParenthesesFixer::class,
        NoBlankLinesAfterClassOpeningFixer::class,
        NoExtraBlankLinesFixer::class,
        StatementIndentationFixer::class,

        __DIR__ . '/src/Psalm/Internal/PreloaderList.php',
        __DIR__ . '/src/Psalm/Internal/Stubs',
        __DIR__ . '/tests/fixtures',
        // 59k lines, takes 45 s and 13 GB of memory
        __DIR__ . '/tests/TaintTest.php',
    ])
    ->withPreparedSets(psr12: true)
    ->withConfiguredRule(FunctionDeclarationFixer::class, [
        'closure_fn_spacing' => 'none',
    ])
    ->withConfiguredRule(OrderedImportsFixer::class, [
        'imports_order' => ['class', 'function', 'const'],
        'case_sensitive' => true,
    ]);
