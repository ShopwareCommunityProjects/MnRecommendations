<?php declare(strict_types=1);

namespace Mn\Recommendations\Cms;

/**
 * The presentation options of the Shopping Experiences element (slot config
 * keys boxLayout, displayMode, elMinWidth, mirroring the product slider).
 * Unknown values fall back to the defaults, so values from the widget route's
 * query string are safe to render.
 *
 * @internal
 */
final class LayoutOptions
{
    public const BOX_LAYOUTS = ['standard', 'image', 'minimal'];

    public const DISPLAY_MODES = ['standard', 'cover', 'contain'];

    public const DEFAULT_MIN_WIDTH = '300px';

    private function __construct(
        public readonly string $boxLayout,
        public readonly string $displayMode,
        public readonly string $elMinWidth,
    ) {
    }

    public static function create(mixed $boxLayout, mixed $displayMode, mixed $elMinWidth): self
    {
        return new self(
            \is_string($boxLayout) && \in_array($boxLayout, self::BOX_LAYOUTS, true) ? $boxLayout : self::BOX_LAYOUTS[0],
            \is_string($displayMode) && \in_array($displayMode, self::DISPLAY_MODES, true) ? $displayMode : self::DISPLAY_MODES[0],
            \is_string($elMinWidth) && preg_match('/^\d{1,4}(\.\d{1,2})?(px|rem|em|%)?$/', $elMinWidth) === 1 ? $elMinWidth : self::DEFAULT_MIN_WIDTH,
        );
    }

    public static function defaults(): self
    {
        return self::create(null, null, null);
    }

    /**
     * @return array{boxLayout: string, displayMode: string, elMinWidth: string}
     */
    public function toArray(): array
    {
        return ['boxLayout' => $this->boxLayout, 'displayMode' => $this->displayMode, 'elMinWidth' => $this->elMinWidth];
    }
}
