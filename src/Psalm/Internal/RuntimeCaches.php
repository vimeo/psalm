<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\TraitAnalyzer;
use Psalm\Internal\Codebase\Functions;
use Psalm\Internal\Codebase\Reflection;
use Psalm\Internal\FileManipulation\ClassDocblockManipulator;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\FileManipulation\FunctionDocblockManipulator;
use Psalm\Internal\FileManipulation\PropertyDocblockManipulator;
use Psalm\Internal\FileManipulation\PropertyWrites;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileReferenceProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Internal\Scanner\ParsedDocblock;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\IssueBuffer;

/**
 * @internal
 * @psalm-capabilities read-props|write-this-props|write-refs|write-globals
 */
abstract class RuntimeCaches
{
    /**
     * @psalm-capabilities read-props|write-this-props|write-refs|write-globals
     */
    public static function clearAll(): void
    {
        IssueBuffer::clearCache();
        Reflection::clearCache();
        Functions::clearCache();
        TypeTokenizer::clearCache();
        FileReferenceProvider::clearCache();
        FileManipulationBuffer::clearCache();
        ClassDocblockManipulator::clearCache();
        FunctionDocblockManipulator::clearCache();
        PropertyDocblockManipulator::clearCache();
        PropertyWrites::clearCache();
        FileAnalyzer::clearCache();
        FunctionLikeAnalyzer::clearCache();
        TraitAnalyzer::clearCache();
        ClassLikeStorageProvider::deleteAll();
        FileStorageProvider::deleteAll();
        StatementsProvider::clearParser();
        ParsedDocblock::resetNewlineBetweenAnnotations();
    }
}
