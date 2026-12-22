<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

/**
 * How many files a request analyses, from what the overlays change for other files. An answer has the value.
 *
 * @internal
 */
enum Strategy: string
{
    /** Nothing another file can see changed: the overlaid files, their inheritors and the files including them */
    case Body = 'S0';

    /** Only the visibility of methods changed: S0 and the files calling them */
    case Visibility = 'S1';

    /** Another change to existing declarations: S0 and the files referencing them */
    case Signature = 'S2';

    /** Declarations were added or removed, or what a class is changed: every project file */
    case Declarations = 'S3';

    /** What the scan registered globally cannot be undone in a scanned process: a process that scans the overlays */
    case Fresh = 'S3-fresh';

    /** The request asked for it: every project file, with the passes over the whole project */
    case WholeProject = 'whole';

    /**
     * Of two changes, the one with the higher rank reaches at least the files of the other
     *
     * @psalm-capabilities read-props
     */
    public function getRank(): int
    {
        return match ($this) {
            self::Body => 0,
            self::Visibility => 1,
            self::Signature => 2,
            self::Declarations => 3,
            self::Fresh => 4,
            self::WholeProject => 5,
        };
    }
}
