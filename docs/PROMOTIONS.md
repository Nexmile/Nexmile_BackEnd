# Promoted placements

Banners on screens other than home, a label saying when one was paid for, and
a count of who saw it.

## What this is, and what it deliberately is not

A restaurant will pay to be at the top. That needs a slot, a label and a number
to show them at the end of the week. It does not need a campaign table, a bid,
a daily budget, an invoice or an attribution window.

Those things exist in an advertising platform because impressions are **billed**,
and every count has to survive an audit by somebody who is paying per thousand
of them. Here a slot is sold for a flat weekly fee agreed in a conversation.
Nothing is charged per impression, so none of that machinery earns its keep —
and an auction built before a single restaurant has paid is machinery built for
demand that may never arrive.

The honest reason to build the small version first: it answers the commercial
question. **Will a restaurant in Madurai pay for a slot?** If five of them pay
₹500 a week and start asking for more control, that is the evidence for
campaigns and budgets, and by then there are real impression numbers to price
against. If nobody pays, three days were spent instead of six weeks.

## The slots

| Placement | Where | Scoped by cuisine |
|---|---|---|
| `home_top` | Above everything on home | no |
| `home_carousel` | The rotating strip on home — where every banner lives today | no |
| `category` | A cuisine listing | yes |
| `search` | Above search results | no |

Adding a slot is a server change the app can ignore: it asks for the placements
it knows how to draw and never sees the rest. Removing one is not, so a slot
that ships is a slot we keep.

A restaurant page slot is **not** built. It needs a scope of its own and it is
the least valuable of the five.

## Endpoints

```
GET  /v1/promotions?placement=search
GET  /v1/promotions?placement=category&cuisine=biryani
POST /v1/promotions/impressions      {"banner_ids": [12, 15]}
POST /v1/promotions/{banner}/click
```

Home keeps serving its own banners inside `GET /home`, in the `banner_top` and
`banners` sections. A second call to draw the first screen somebody opens is
the one request worth not making.

One `GET /promotions` per screen open, not per frame. The answer is the same
for every customer and is cached, so it is cheap — but it is still a request,
and the server it runs on is small.

### What comes back

```json
{
  "data": [
    {
      "id": 12,
      "image_url": "https://…",
      "alt_text": "Biryani week at Nowsin",
      "placement": "category",
      "sponsored": true,
      "action": { "type": "restaurant", "value": "41" }
    }
  ]
}
```

**`sponsored: true` means the app must draw a Sponsored label.** It is sent on
every banner, including the house ones, so the app never has to read anything
into the field being absent.

That is not a styling preference. Undisclosed paid placement is an
advertising-standards problem in India, and the one part of this feature that
is legally load-bearing. The admin screen says the same thing at the moment
somebody ticks the box, rather than in a policy document nobody opens.

### Cuisine scope

`cuisine` is a **slug**, because that is what the app already holds — the home
screen hands it cuisine slugs, never ids.

A category request returns that cuisine's banners **and** the ones not narrowed
to any cuisine. That is why the scope is two conditions rather than an
equality: a plain `cuisine_id = x` would hide every house banner the moment one
restaurant bought one category.

An unknown slug is not an error. It means a cuisine was renamed or retired
while somebody had the screen open, and the honest answer is the unscoped
banners rather than a blank screen.

## Counting

One row per banner per day in `banner_stats`, not one row per impression. A
month of a busy banner is thirty rows rather than several million, and it
answers the only question anybody asks: *what did my slot do last week?*

Rules the server applies:

- **Only live banners count.** A banner switched off an hour ago cannot have
  been drawn, so counting it would inflate the one number a restaurant is shown.
- **Ids are deduplicated per request.** A screen that draws the same banner
  twice is one impression — the customer saw it once, whatever the layout did.
- **At most 20 ids per call.** A request claiming two hundred is a bug or
  somebody inflating a number.
- **Always 202, even when nothing was counted.** A tracking call must never
  hand the app an error to handle. The worst case is a banner undercounted,
  which is the right way round.

### These numbers are not an invoice

They are incremented by the customer app, and an app can be made to say
anything. For a flat weekly fee that is fine: nobody gains by inflating a
figure nobody is charged for.

**The day a rupee depends on one of these counts, this is no longer good
enough.** That day needs server-side viewability, a signed tracking token tied
to the response that served the banner, bot filtering and a real events
pipeline — which is most of the work in the full advertising spec, and the
reason it is most of the work.

## Admin

Admin → Merchandising. The banner form now carries the slot, the cuisine scope,
who paid for it, and the Sponsored tick. Each banner lists its **last 7 days**:
seen, tapped, and the rate between them — seven days because that is the unit a
slot is sold in. A lifetime total flatters an old banner and tells a new
owner's restaurant nothing.

`merchant_id` records who paid. It is null for our own merchandising, which is
most banners, and it exists so the weekly conversation can be answered from one
query rather than from somebody's memory of which banner belonged to whom.

## Caching

Placements are cached per slot and cuisine for `PROMOTIONS_CACHE_SECONDS`
(60 by default). That is a set of keys nobody can enumerate to delete, so each
key carries a **version** that any merchandising save bumps. The old entries
are never asked for again and expire on their own.

Without that, an admin switching a banner off would watch it keep serving and
reasonably conclude the switch is broken.

## When this becomes the bigger thing

In order, and only when the previous one has happened:

1. A restaurant pays for a slot and asks for another.
2. Several want the same slot in the same week → scheduling by slot, so two
   paid banners cannot silently share a space one of them bought.
3. Somebody asks to pay by result rather than by week → real tracking first:
   signed tokens, viewability, bot filtering. **Not budgets.**
4. More demand than slots → only now is an auction the answer, because only
   now is there something to auction.

Each step is weeks of work. None of them is worth doing before the step above
it has actually happened.
