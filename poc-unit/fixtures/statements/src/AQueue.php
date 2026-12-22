<?php

final class AQueue extends Middle
{
    public function show(): void
    {
        echo $this->first((string) $_GET['job']);
    }
}

(new AQueue())->show();
