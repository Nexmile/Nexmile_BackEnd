# Closing an account

Deleting a Nexmile account, for customers and delivery partners.

Both apps need this before the Play Store will take them, and the rules differ
by role: a customer waiting on dinner and a rider owed a week's wages are not
the same situation.


Google Play requires that a person can delete their account from inside the
app, and that there is a **public web page** where they can ask for it without
installing anything. Both exist: the endpoints below, and
`https://nexmile.in/delete-account`.

That requirement sets the shape of every rule here. They may refuse for a few
minutes; none of them may refuse indefinitely. A rule that could trap somebody
in an app they want to leave is a rule written wrongly, however good the reason
sounds.

```
GET    /v1/profile/closure   -> may this account close, and why not
DELETE /v1/profile           -> close it
```

### Ask before you offer the button

```json
{
  "data": {
    "can_close": false,
    "blockers": [
      { "code": "ORDER_IN_HAND",
        "message": "Finish or hand back the delivery you are carrying before closing your account." }
    ],
    "forfeited_wallet_balance": 240.50,
    "retained": [
      "Past orders and invoices, for tax and accounting.",
      "Identity and bank documents already verified, for as long as the privacy policy states."
    ]
  }
}
```

Called on the settings screen so the reason appears there, rather than after
somebody has tapped "delete my account" and steeled themselves for it.

**Show `message` as it is.** The sentences carry amounts an app cannot word for
itself — "₹1,240.00 is still to be paid to you" needs the figure, and the figure
is only known here.

### What refuses, and with what

| Code | Status | When |
|---|---|---|
| `ORDER_IN_HAND` | 409 | A customer has an order on its way, or a rider is carrying one |
| `PAYOUT_OWED` | 409 | A rider is owed money not yet settled |
| `STOREFRONT_OPEN` | 422 | A merchant is still accepting orders |

409 because nothing is wrong with the request — it conflicts with the state of
an order or a payout. The merchant rule answered 422 from before any of this
existed and is left alone rather than churned as a side effect.

**`PAYOUT_OWED` covers two things**, because a week that has not been run yet
has no statement to read: statements calculated and unpaid, *and* deliveries
since the last statement ended. The second is where a rider who quits on a
Wednesday would otherwise lose three days of earnings.

### The wallet balance is reported, never a blocker

A closed-loop balance cannot be paid out to a bank account by design. Refusing
to close an account over ₹240 nobody can withdraw would trap the person, so the
amount is named instead — in the pre-check and again in the success response:

```json
{ "message": "Your account has been closed.", "forfeited_wallet_balance": 240.50 }
```

**Confirm the loss in the app before calling `DELETE`.** That warning belongs on
the screen that asks, not in a support ticket a week later.

### What closing actually does

Deleted: name, email, phone, profile photo, saved addresses and delivery
instructions, cart, preferences, notification settings. Every session goes
immediately — whatever else closing an account means, it means the phone in
somebody's hand stops working.

A **rider is taken off duty in the same action**. Otherwise the dispatch board
keeps offering orders to somebody who can no longer sign in: it reads duty
status and knows nothing about soft deletes, so the offer rings on a dead phone
and the order waits.

Kept, on purpose: orders, payments and invoices, because Indian tax law requires
records of money that moved; and for riders, verified identity, licence and bank
documents plus settlement statements, because those are the evidence behind
payments already made and what an audit asks for. Retention periods are in the
privacy policy. The row is soft deleted rather than erased, so nothing is
orphaned.
