<?php

require __DIR__ . '/settings.php';

function show(): void
{
    global $path;
    echo $path;
}

show();
