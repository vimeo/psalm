<?php

final class BQueue extends Middle
{
    public function show(): void
    {
        echo $this->first((string) $_GET['job']);
    }
}

(new BQueue())->show();
