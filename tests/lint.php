<?php

// Dependency-free syntax verification, including newly added files.
$root = dirname(__DIR__);
$checked = 0;
$failures = [];
foreach (['app', 'bootstrap', 'database', 'routes', 'tests'] as $directory) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $process = proc_open([PHP_BINARY, '-l', $file->getPathname()], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        if (! is_resource($process)) {
            throw new RuntimeException('Could not start PHP syntax check.');
        }
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        if (proc_close($process) !== 0) {
            $failures[] = $output;
        }
        $checked++;
    }
}
echo json_encode(['checked' => $checked, 'failures' => $failures], JSON_PRETTY_PRINT).PHP_EOL;
exit($failures ? 1 : 0);
