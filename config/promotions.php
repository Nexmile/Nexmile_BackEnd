<?php

return [

    /*
     * How long a placement's banners are reused before being read again.
     *
     * Every screen open asks for its slot, and the answer is the same for
     * everybody — merchandising is not personalised here. Short enough that an
     * admin who switches a banner off sees it go within the minute, long
     * enough that a busy evening is not one query per screen per customer.
     *
     * An edit does not wait for this: saving any banner bumps the cache
     * version and every placement is read fresh on the next request.
     */
    'cache_seconds' => env('PROMOTIONS_CACHE_SECONDS', 60),

    /*
     * The most banners returned for one slot.
     *
     * A carousel nobody swipes to the end of is inventory sold twice. Four is
     * about where a customer stops looking.
     */
    'per_placement' => env('PROMOTIONS_PER_PLACEMENT', 4),

    /*
     * The most banner ids one impression call may report.
     *
     * A screen draws a handful. A request claiming two hundred is either a
     * bug or somebody inflating a number, and neither should be counted.
     */
    'max_impressions_per_request' => 20,

    /*
     * Tracking calls a customer may make a minute.
     *
     * Generous on purpose: a customer scrolling fast through several screens
     * is ordinary, and a dropped count is better than a blocked screen. It is
     * here to stop a loop, not to police a person.
     */
    'rate_limit_per_minute' => env('PROMOTIONS_RATE_LIMIT', 60),

];
