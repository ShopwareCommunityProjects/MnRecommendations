<?php declare(strict_types=1);

namespace Mn\Recommendations\Cms;

use Mn\Recommendations\Core\BoxSettings;

/**
 * The presentation options of the Shopping Experiences element (slot config
 * keys boxLayout, displayMode, elMinWidth, mirroring the product slider, and
 * boxSettings). Unknown values fall back to the defaults, so values from the
 * widget route's query string are safe to render.
 *
 * boxSettings is null when the element has no saved box settings (key
 * missing, or value null as the administration stores it for an untouched
 * element): the element then renders exactly as before box settings existed.
 *
 * @internal
 */
final class LayoutOptions implements \JsonSerializable
{
    public const BOX_LAYOUTS = ['standard', 'image', 'minimal'];

    public const DISPLAY_MODES = ['standard', 'cover', 'contain'];

    public const DEFAULT_MIN_WIDTH = '300px';

    private function __construct(
        public readonly string $boxLayout,
        public readonly string $displayMode,
        public readonly string $elMinWidth,
        public readonly ?BoxSettings $boxSettings,
    ) {
    }

    public static function create(mixed $boxLayout, mixed $displayMode, mixed $elMinWidth, ?BoxSettings $boxSettings = null): self
    {
        return new self(
            \is_string($boxLayout) && \in_array($boxLayout, self::BOX_LAYOUTS, true) ? $boxLayout : self::BOX_LAYOUTS[0],
            \is_string($displayMode) && \in_array($displayMode, self::DISPLAY_MODES, true) ? $displayMode : self::DISPLAY_MODES[0],
            \is_string($elMinWidth) && preg_match('/^\d{1,4}(\.\d{1,2})?(px|rem|em|%)?$/', $elMinWidth) === 1 ? $elMinWidth : self::DEFAULT_MIN_WIDTH,
            $boxSettings,
        );
    }

    /**
     * The options of the widget route's query (boxLayout, displayMode,
     * elMinWidth, and boxSize/boxParts as written by BoxSettings::toQuery()).
     * Shopper-visible input: invalid values fall back to the defaults, box
     * settings are repaired as BoxSettings::fromQuery() does (unknown parts
     * dropped, unknown size normal, name added without name and image), and
     * a non-string box value means no box settings.
     *
     * @param array<array-key, mixed> $query
     */
    public static function fromQuery(array $query): self
    {
        return self::create(
            $query['boxLayout'] ?? null,
            $query['displayMode'] ?? null,
            $query['elMinWidth'] ?? null,
            BoxSettings::fromQuery($query),
        );
    }

    public static function defaults(): self
    {
        return self::create(null, null, null);
    }

    /**
     * The legacy presentation options (template variables of the first release).
     *
     * @return array{boxLayout: string, displayMode: string, elMinWidth: string}
     */
    public function toArray(): array
    {
        return ['boxLayout' => $this->boxLayout, 'displayMode' => $this->displayMode, 'elMinWidth' => $this->elMinWidth];
    }

    /**
     * @return array{boxLayout: string, displayMode: string, elMinWidth: string, boxSettings: array{v: int, size: string, parts: list<string>}|null}
     */
    public function jsonSerialize(): array
    {
        return [...$this->toArray(), 'boxSettings' => $this->boxSettings?->toArray()];
    }
}
