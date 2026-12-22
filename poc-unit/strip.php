<?php

// Removes the hooks of the audit (UnitLog, ReadLog::trace()) from a copy of the engine, for the measurements of the cost:
// only the reads recorded and the results kept per file remain.
// usage: php strip.php <copy of the checkout>
$hooks = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($argv[1] . '/src/Psalm', FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() !== 'php' || in_array($file->getFilename(), ['UnitLog.php', 'ReadLog.php', 'UnitRecords.php'], true)) {
        continue;
    }
    $code = file_get_contents($file->getPathname());
    $stripped = preg_replace(
        ['/^ *\\\\Psalm\\\\Internal\\\\UnitLog::\$unit === null\n *\|\| \\\\Psalm\\\\Internal\\\\UnitLog::add\(.*?\);\n/ms', '/^ *\\\\Psalm\\\\Internal\\\\ReadLog::trace\(.*\);\n/m'],
        '',
        $code,
        -1,
        $n,
    );
    if ($n > 0) {
        file_put_contents($file->getPathname(), $stripped);
        $hooks += $n;
    }
}
echo $hooks, " hooks removed\n";
