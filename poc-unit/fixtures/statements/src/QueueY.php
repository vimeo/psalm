<?php

final class QueueY extends Middle
{
    public function show(): void
    {
        echo $this->first((string) $_GET['job']);
    }
}

(new QueueY())->show();
