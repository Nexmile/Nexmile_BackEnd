<?php

namespace App\Enums;

/**
 * Which slot on which screen a banner fills.
 *
 * A slot, not a screen. The app decides where in its own layout a slot is
 * drawn, and more than one screen can share one — search results and a
 * category listing are the same kind of space to a customer looking at them.
 *
 * Adding a case here is a server change the app can ignore: it asks for the
 * placements it knows how to draw and never sees the rest. Removing one is
 * not, so a slot that ships is a slot we keep.
 */
enum BannerPlacement: string
{
    /** Above everything on the home screen. One slot, the one worth paying for. */
    case HomeTop = 'home_top';

    /** The rotating strip on home. Where every banner lives today. */
    case HomeCarousel = 'home_carousel';

    /** On a cuisine listing, optionally scoped to one cuisine. */
    case Category = 'category';

    /** Above search results. */
    case Search = 'search';

    /**
     * The placements a cuisine can narrow.
     *
     * Only the category screen knows which cuisine it is showing. Scoping a
     * home banner to "biryani" would mean a banner that never appears, which
     * is worse than one that is refused.
     */
    public function acceptsCuisine(): bool
    {
        return $this === self::Category;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
