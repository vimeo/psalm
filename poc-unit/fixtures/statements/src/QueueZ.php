<?php

final class QueueZ extends Middle
{
    public function show(): void
    {
        echo $this->first((string) $_GET['job']);
    }
}

(new QueueZ())->show();
