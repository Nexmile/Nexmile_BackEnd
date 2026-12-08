# Order chat — customer ↔ rider

Text and one-tap quick replies between a customer and the person bringing their
food. One thread per order per rider, alive from assignment until an hour after
the delivery ends.

Base URL: `https://api.nexmile.in/api/v1`
Always send `Accept: application/json`.

## It switches on from the server

Nothing appears in either app until a response carries a `chat` object with
`enabled: true`. Until then the customer's Message button opens SMS and the
rider sees no chat button at all — which is the state every order is in before
a rider takes it.

```json
"chat": { "enabled": true, "can_send": true, "unread": 2 }
```

| Field | Meaning |
|---|---|
| `enabled` | A rider is assigned, so a thread exists. False before that. |
| `can_send` | Writable. False once the thread closes; history stays readable. |
| `unread` | The other side's messages this user has not read. Draw as a badge. |

Sent on:

- `GET /orders/{id}/track` — the customer. On the tracking poll because that is
  the screen already open during a delivery, and a badge nobody polls for is a
  badge nobody sees.
- `GET /rider/orders` and `GET /rider/orders/{id}` — the rider.

**`enabled` stays true after closing.** Only `can_send` goes false. The apps
show "this chat has closed" over a readable history, because the argument that
needs a transcript starts after the delivery, not during it.

## Read the thread

```http
GET /orders/{id}/chat/messages?after_id=123          # customer
GET /rider/orders/{id}/chat/messages?after_id=123    # rider
```

Without `after_id`, the whole thread, oldest first. With it, only `id >
after_id`.

**Poll every four seconds only while the chat is on screen.** Never in the
background — there is a push for that case, and an idle thread that polls is a
battery complaint and a bill.

**Reading marks the other side's messages read.** There is no separate call, and
asking for one would mean a second request every four seconds from a phone on a
metered connection. The badge clears on the next poll rather than mid-screen.

```json
{
  "data": [ { "...": "message" } ],
  "meta": {
    "can_send": true,
    "read_up_to_id": 118,
    "rider": { "name": "Nazrul Islam", "phone": "9800000010" },
    "restaurant_name": "Ponnusamy Hotel"
  }
}
```

`read_up_to_id` is the newest of **this user's own** messages the other side has
read — the single word "Seen". **Null until they have read anything**, which
shows as nothing at all rather than as "unseen": a delivery partner riding a
motorcycle has not snubbed anybody.

The rider endpoint sends `contact` in place of `rider`:

```json
"contact": { "name": "Lakshmi Amma", "phone": "9876543210" }
```

**`contact` is whoever is taking the delivery, not the account holder.** A
customer ordering for their parents puts their parents' number in, and a rider
who rings the account holder is calling a different city. The delivery screen
already sends these two fields for that reason; the chat header agrees with it,
so the name above the thread and the name on the delivery card are the same
person.

The names are in `meta` because a chat opened from a notification has nothing
else to put at the top of the screen.

## Send a message

```http
POST /orders/{id}/chat/messages             # customer
POST /rider/orders/{id}/chat/messages       # rider

{ "body": "Flat 3B, second floor",
  "client_id": "c1f0a3d2-0000-4000-8000-000000000001",
  "quick_reply": "leave_at_door" }
```

| Code | Meaning |
|---|---|
| **201** | Stored, and the other side has been notified. `{"data": message}` |
| **409** | The thread has closed. Switch to the closed state; do not retry. |
| **422** | Too long, empty, or a `quick_reply` this server does not know. Show `message` as it is. |
| **429** | Twenty messages a minute, per person. |

**`client_id` is the idempotency key.** A uuid made on the handset, the same one
on a retry. Send it: losing the *response* rather than the request is the normal
case on these networks, and without this a retry is a second bubble. The same
`client_id` returns the original message and sends nothing to the other side
twice. A unique index on `(order_id, client_id)` enforces it, so two retries
arriving in the same millisecond still produce one message.

Messages sent without a `client_id` are never collapsed together.

Body is capped at **500 characters**. One line for a door instruction, wide
enough for a pasted address, narrow enough that nobody writes a complaint here
instead of to support where it would be answered.

## Message shape

```json
{
  "id": 124,
  "client_id": "c1f0a3d2-…",
  "sender": "customer",
  "body": "Please leave it at the door",
  "quick_reply": "leave_at_door",
  "system_code": null,
  "created_at": "2026-12-08T13:39:00.000000Z"
}
```

`id` is an increasing integer and the only thing to page on — both `after_id`
and `read_up_to_id` are this value.

`sender` is `customer`, `rider` or `system`.

`created_at` is the same format as `placed_at` and `delivered_at` everywhere
else in this API, microseconds included. It is not special-cased.

## Quick replies are codes, never sentences

This is the whole point of the feature. A rider taps "I've arrived" in Hindi and
a Tamil customer reads it in Tamil, because what crosses the wire is `arrived`
and each app holds its own wording.

**When `quick_reply` is set, render the code and ignore `body`.** `body` arrives
in the *sender's* language — showing it would hand a Tamil customer a Hindi
sentence, which is the one thing the codes exist to prevent. It is stored as a
fallback for an app that does not know a code yet, and so a support agent
reading a transcript in three months sees prose rather than identifiers.

Customer codes: `leave_at_door`, `call_on_arrival`, `coming_down`,
`wait_few_minutes`

Rider codes: `on_my_way`, `at_restaurant`, `arrived`, `traffic`, `cant_find`,
`come_to_gate`

Closed sets, validated on the way in. **An unknown code is a 422, not a stored
row** — a typo in an app build should fail loudly at the sender rather than
arrive as a blank bubble on a stranger's phone with nothing in the database to
explain it. Each side's set is its own: a customer sending `arrived` is refused.

Adding a code is a release on both sides, server first.

## System lines

`sender: "system"` with a `system_code`. Show centred.

| `system_code` | When |
|---|---|
| `rider_changed` | A different rider took the order over. |

**Render from `system_code`, in the reader's language.** `body` holds an English
copy for an app that does not know the code and for transcripts. A system line
reading "Your delivery partner changed" in English on a Tamil customer's screen
would break the same promise the quick replies keep.

System lines are **never counted as unread** and never pushed. Nobody needs a
badge telling them the platform spoke.

## Push

One per new message, to the other party.

```json
{ "type": "order.chat", "order_id": "…", "message_id": "…" }
```

plus a visible notification. Tapping opens the chat.

- To the customer: titled `Nazrul (Delivery partner)`.
- To the rider: titled with the delivery contact's first name — the same person
  the delivery card names, so a rider is not told "Anand" wrote while the card
  says "Lakshmi".

**A quick reply is worded in the reader's language on the lock screen too.** The
code is what was stored, so the notification is built from the recipient's own
locale rather than the sender's. A typed message cannot be translated and is
passed through as written, which is the honest fallback: those are the sender's
own words.

**Suppress the notification client-side for the thread you have on screen.** The
server always sends it. A "skip the push if they polled in the last ten seconds"
rule would mean a database write on every four-second poll of every open chat to
avoid one notification — and the app knows which thread is open instantly and for
free.

## Reassignment

When a rider releases an order and someone else takes it:

- The new rider gets an **empty screen**. The previous thread may name a gate
  code and a back door — facts about where somebody lives, shared with a rider
  who no longer has the job.
- The customer keeps the **whole history**; they were party to all of it.
- A `rider_changed` system line is added to the customer's thread, so the bubble
  above has an explanation.

That line is written **only if something was actually said**. An order released
before a word was exchanged needs no notice — the customer was already told a
rider was assigned by push, and a second notice about a conversation that never
happened is noise.

## Closing

An hour after `delivered_at` or `cancelled_at`, from
`config('chat.open_minutes_after_close')`.

Sixty minutes because "it never arrived" and "you left it at the wrong gate"
start after the app says delivered. Past that the rider is three streets away on
somebody else's dinner and support is the right answer.

History stays readable indefinitely after closing. Threads are kept **90 days**
(`CHAT_RETENTION_DAYS`).

## What is not in v1

**Photos and live location.** Coming later; the field names will be added to the
message shape rather than replacing anything here.

**Number masking.** Riders and customers already see each other's numbers for
calling, on the tracking screen and the delivery card, so the chat header is
consistent with what both apps already show. Say so if you would rather mask
them and it becomes a server change, not an app one.

**Support agent access.** Agents are on the BPO platform, which deliberately
never receives rider phone numbers or rider GPS. Transcripts will be exposed
through the existing service API behind a read-only scope with phone numbers
redacted, rather than handed across wholesale. No app impact.
