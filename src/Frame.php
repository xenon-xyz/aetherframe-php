<?php

declare(strict_types=1);

namespace Aetherframe\Sdk;

use InvalidArgumentException;

/**
 * A hosted frame: the permalink aetherframe issued, its dimensions and theme, and the placement
 * flags it renders with. The complete permalink, revision marker and theme included, is the
 * frame's identity.
 */
final readonly class Frame
{
    /** the theme grammar: a preset, or the two-character code of one of the account's themes */
    public const THEME = 'dark|light|ethereal|[A-Za-z0-9]{2}';

    /** a six-character code, an optional four-character revision marker, the size and the theme */
    private const PERMALINK = '~\Ahttps://aef\.to/[A-Za-z0-9]{6}(?:\+[A-Za-z0-9]{4})?'
        . '\?w=([1-9][0-9]{0,3})&h=([1-9][0-9]{0,3})'
        . '(?:&t=(' . self::THEME . '))?\z~';

    private const MAX_DIMENSION = 8000;

    private const MAX_ASPECT_RATIO = 20;

    private function __construct(
        public string $src,
        public int $width,
        public int $height,
        public ?string $theme,
        public bool $lazy,
        public bool $manual,
    ) {}

    /**
     * The frame of a stored permalink, such as a frame's `src`.
     *
     * @throws InvalidArgumentException when `$src` is outside the permalink format, or its size
     *     exceeds 8000 pixels or a 20:1 ratio
     */
    public static function fromPermalink(string $src, bool $lazy = true, bool $manual = false): self
    {
        if (preg_match(self::PERMALINK, $src, $match) !== 1) {
            throw new InvalidArgumentException(
                'the permalink must be the complete https permalink aetherframe issued.',
            );
        }
        $width = (int) $match[1];
        $height = (int) $match[2];
        $longer = max($width, $height);
        if ($longer > self::MAX_DIMENSION || $longer > self::MAX_ASPECT_RATIO * min($width, $height)) {
            throw new InvalidArgumentException(
                'the permalink dimensions must stay within 8000 pixels and a 20:1 ratio.',
            );
        }

        return new self($src, $width, $height, $match[3] ?? null, $lazy, $manual);
    }
}
