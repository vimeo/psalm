<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

/**
 * How many files a request analyses, from what the overlays change for other files
 *
 * @internal
 * @psalm-pure
 */
final class Strategy
{
    /** Nothing another file can see changed: the overlaid files, their inheritors and the files including them */
    public const BODY = 'S0';

    /** Only the visibility of members changed: S0 and the files referencing those members */
    public const VISIBILITY = 'S1';

    /** Another change to existing declarations: S0 and the files referencing them, or every project file */
    public const SIGNATURE = 'S2';

    /** Declarations were added or removed: every project file */
    public const DECLARATIONS = 'S3';

    /** What the scan registered globally cannot be undone in a scanned process: a process that scans the overlays */
    public const FRESH = 'S3-fresh';

    /** The request asked for it: every project file, with the passes over the whole project */
    public const WHOLE_PROJECT = 'whole';
}
