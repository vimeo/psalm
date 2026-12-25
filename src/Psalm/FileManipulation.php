<?php

declare(strict_types=1);

namespace Psalm;

use function hash;
use function strlen;
use function strrpos;
use function strspn;
use function substr;
use function trim;

/**
 * @psalm-external-mutation-free
 * @api
 */
final class FileManipulation
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        public int $start,
        public int $end,
        public string $insertion_text,
        public bool $preserve_indentation = false,
        public bool $remove_trailing_newline = false,
    ) {
    }

    /**
     * @psalm-mutation-free
     */
    public function getKey(): string
    {
        return $this->start === $this->end
            ? ($this->start . ':' . hash('xxh3', $this->insertion_text))
            : ($this->start . ':' . $this->end);
    }

    /**
     * @psalm-external-mutation-free
     */
    public function transform(string $existing_contents): string
    {
        if ($this->preserve_indentation) {
            $newline_pos = strrpos($existing_contents, "\n", $this->start - strlen($existing_contents));

            $newline_pos = $newline_pos !== false ? $newline_pos + 1 : 0;

            $indentation = substr($existing_contents, $newline_pos, $this->start - $newline_pos);

            if (trim($indentation) === '') {
                $this->insertion_text .= $indentation;
            }
        }

        $newline_pos = $this->end + strspn($existing_contents, "\r", $this->end, 1);

        if ($this->remove_trailing_newline && ($existing_contents[$newline_pos] ?? '') === "\n") {
            $end = $newline_pos + 1;
            $newline_pos = strrpos($existing_contents, "\n", $this->start - strlen($existing_contents));

            $newline_pos = $newline_pos !== false ? $newline_pos + 1 : 0;

            $indentation = substr($existing_contents, $newline_pos, $this->start - $newline_pos);

            if (trim($indentation) === '') {
                $this->start -= strlen($indentation);
                $this->end = $end;
            }
        }

        return substr($existing_contents, 0, $this->start)
            . $this->insertion_text
            . substr($existing_contents, $this->end);
    }
}
