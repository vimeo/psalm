<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\Type\TaintKind;

use function preg_match;
use function preg_replace;

/**
 * The place of a value in a string can remove some of its taints: after a literal start fixing the server of a URL
 * (`'https://example.com/' . $value`), the value can't choose that server, and after one fixing its scheme (`'/'`,
 * `'?page='`), it can't make the URL run code (`javascript:`). That only holds while the start stays there. Text put
 * before it (`$base . $url`) can make the start choose nothing (`$base` may be `/`), and a function cutting the string
 * (`substr($url, 20)`) can return the value alone.
 *
 * So a place in a string removes these taints from a flow, but keeps their shadows: what the flow had of them.
 * Every other removal of a taint, an escape, removes its shadow too. Where text is put before the value, or a builtin
 * cuts, transforms or reorders it, the flow gets back the taints it has the shadows of (`restored_taints` of a path).
 *
 * So does base64url, which holds no character of a path or of the syntax of a URL: the flow gets `file` and
 * `url_component` back where a builtin may replace its characters, or decodes it (see Base64Characters).
 *
 * A shadow is never a sink: what follows a URL start can't choose its server, as long as the start stays.
 *
 * @internal
 * @psalm-immutable
 */
final class TaintShadows
{
    /** the taints with a shadow: `ssrf`, `file`, `url_path`, `redirect`, `url_scheme` and `url_component` */
    public const SHADOWED = TaintKind::INPUT_SSRF
        | TaintKind::INPUT_FILE
        | TaintKind::INPUT_URL_PATH
        | TaintKind::INPUT_REDIRECT
        | TaintKind::INPUT_URL_SCHEME
        | TaintKind::INPUT_URL_COMPONENT;

    public const ALL = TaintKind::SHADOW_SSRF
        | TaintKind::SHADOW_FILE
        | TaintKind::SHADOW_URL_PATH
        | TaintKind::SHADOW_REDIRECT
        | TaintKind::SHADOW_REDIRECT_HOST
        | TaintKind::SHADOW_URL_SCHEME
        | self::ENCODED;

    /**
     * What only a builtin that may replace the characters of a value gives back, not one cutting or reordering them,
     * nor text put before it. A flow has SHADOW_FILE, the other shadow of `file`, only with SHADOW_ENCODED_FILE.
     */
    public const ENCODED = TaintKind::SHADOW_URL_COMPONENT | TaintKind::SHADOW_ENCODED_FILE;

    /** What no sink reports, nor any annotation or plugin names */
    public const INTERNAL = self::ALL | TaintKind::ENCODED_INPUT;

    /**
     * What text put before a value gives back: whether it chooses a server or a file depends on all the text before it.
     * In the query or the path after the host (`url_path`, `redirect`), it stays there whatever comes before it. In the
     * first segment of a path from the root, it doesn't: `SHADOW_REDIRECT_HOST`, a shadow of `redirect` a flow has only
     * with SHADOW_REDIRECT. Whether a URL runs code (`url_scheme`) depends on all the text before the value too:
     * unknown text may be `javascript:`.
     */
    public const BEFORE_VALUE = TaintKind::SHADOW_SSRF
        | TaintKind::SHADOW_FILE
        | TaintKind::SHADOW_REDIRECT_HOST
        | TaintKind::SHADOW_URL_SCHEME;

    /** INPUT_SSRF and INPUT_FILE are bits 9 and 10, their shadows 27 and 28 */
    private const SERVER_SHIFT = 18;

    /** INPUT_URL_PATH, INPUT_REDIRECT and INPUT_URL_SCHEME are bits 19, 20 and 23, their shadows 29, 30 and 33 */
    private const PATH_SHIFT = 10;

    /** INPUT_REDIRECT is bit 20, SHADOW_REDIRECT_HOST 31 */
    private const HOST_SHIFT = 11;

    /** INPUT_URL_COMPONENT is bit 18, its shadow 35 */
    private const COMPONENT_SHIFT = 17;

    /** INPUT_FILE is bit 10, SHADOW_FILE 28, SHADOW_ENCODED_FILE 36 */
    private const ENCODED_FILE_SHIFT = 26;
    private const FILE_SHADOWS_SHIFT = 8;

    /**
     * What text starting with any of $starts gives back put before a value, where $complete tells whether these are all
     * of the text: a value that a URL start of its own fixed the server for still can't choose it when the text is
     * - nothing, or the name of a `Location` header;
     * - a network scheme and a host, as `https://example.com`: a URL start has a `/` ending that host;
     * - the start of a relative path, as `cache` or `cache/`: not a stream wrapper (`php://filter/read=`), nor a `/`
     *   making `/x` the start of `//x`. What was sent to a server can then be a local file.
     *
     * A value that a URL start of its own kept from running code still can't when the text is nothing, or fixes a
     * scheme that doesn't run code itself (see StringContext::fixesUrlScheme()) without opening a URL attribute in
     * markup.
     *
     * @param list<string> $starts
     * @psalm-pure
     */
    public static function restoredBy(array $starts, bool $complete): int
    {
        if ($starts === []) {
            return self::BEFORE_VALUE;
        }

        $restored_taints = 0;

        foreach ($starts as $start) {
            // the start of a URL, or markup in which a URL attribute is open (`<a href="`)
            if (!($complete && $start === '')
                && (!StringContext::fixesUrlScheme($start)
                    || (StringContext::getForLiterals([$start])->getSinkTaints() & TaintKind::INPUT_URL_SCHEME) !== 0)
            ) {
                $restored_taints |= TaintKind::SHADOW_URL_SCHEME;
            }

            $start = (string) preg_replace('/^\s*location\s*:\s*/i', '', $start);

            if (($complete && $start === '') || preg_match('~^(?:https?|ftps?)://[^/?#\\\\\s]~i', $start) === 1) {
                continue;
            }

            $restored_taints |= preg_match(
                $complete ? '~^[^:/?#\\\\\s][^:]*+$~' : '~^[^:/?#\\\\\s]++[/?#]~',
                $start,
            ) === 1
                ? TaintKind::SHADOW_FILE
                : self::BEFORE_VALUE & ~TaintKind::SHADOW_URL_SCHEME;
        }

        return $restored_taints;
    }

    /**
     * The shadows of the taints of $taints, and those SHADOW_REDIRECT_HOST and SHADOW_FILE come with
     *
     * @psalm-pure
     */
    public static function of(int $taints): int
    {
        return (($taints & (TaintKind::INPUT_SSRF | TaintKind::INPUT_FILE)) << self::SERVER_SHIFT)
            | (($taints & (TaintKind::INPUT_URL_PATH | TaintKind::INPUT_REDIRECT | TaintKind::INPUT_URL_SCHEME))
                << self::PATH_SHIFT)
            | (($taints & TaintKind::INPUT_REDIRECT) << self::HOST_SHIFT)
            | (($taints & TaintKind::SHADOW_REDIRECT_HOST) >> 1)
            | (($taints & TaintKind::INPUT_URL_COMPONENT) << self::COMPONENT_SHIFT)
            | (($taints & TaintKind::INPUT_FILE) << self::ENCODED_FILE_SHIFT)
            | (($taints & TaintKind::SHADOW_FILE) << self::FILE_SHADOWS_SHIFT);
    }

    /**
     * The taints of the shadows of $taints, with SHADOW_REDIRECT_HOST if SHADOW_REDIRECT gives `redirect` back, and
     * SHADOW_FILE if SHADOW_ENCODED_FILE gives `file` back
     *
     * @psalm-pure
     */
    public static function restore(int $taints): int
    {
        return (($taints & (TaintKind::SHADOW_SSRF | TaintKind::SHADOW_FILE)) >> self::SERVER_SHIFT)
            | (($taints & (TaintKind::SHADOW_URL_PATH | TaintKind::SHADOW_REDIRECT | TaintKind::SHADOW_URL_SCHEME))
                >> self::PATH_SHIFT)
            | (($taints & TaintKind::SHADOW_REDIRECT_HOST) >> self::HOST_SHIFT)
            | (($taints & TaintKind::SHADOW_REDIRECT) << 1)
            | (($taints & TaintKind::SHADOW_URL_COMPONENT) >> self::COMPONENT_SHIFT)
            | (($taints & TaintKind::SHADOW_ENCODED_FILE) >> self::ENCODED_FILE_SHIFT)
            | (($taints & TaintKind::SHADOW_ENCODED_FILE) >> self::FILE_SHADOWS_SHIFT);
    }
}
