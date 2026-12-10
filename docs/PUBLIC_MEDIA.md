# Public media

Food photography served from a bucket anybody can read, so a phone can cache
it. Everything else stays signed.

## The measurement that caused this

`GET /v1/home` on production, 10 December:

```
raw payload              124,097 bytes
of which `cuisines`      115,932 bytes   (93%)
cuisine image URL length   1,876 characters each
cuisine images            560,040 bytes across 60 files
```

Ninety-three per cent of the home screen was AWS signature strings. Each
cuisine tile is a 9 KB picture behind an 1,876-character presigned URL,
because the bucket blocks public access and the server signs with an instance
role, whose session token is enormous.

Worse than the size: **the signature changes every second.** Confirmed by
generating the same object's URL three seconds apart — `X-Amz-Date` and
`X-Amz-Signature` both differ. The home payload is cached for 60 seconds, so
every minute produces a fresh set of URLs, the phone's image cache misses
every one of them, and **560 KB of unchanged pictures downloads again on
every app open.**

Gzip (see DEPLOYMENT.md) took the JSON from 124 KB to 7.5 KB. It cannot touch
the 560 KB of images, because the problem is not their size — it is that they
are never reused.

## Two disks, and why it is not one bucket with prefixes

| | holds | URLs |
|---|---|---|
| `s3_public` | `banners` `categories` `collections` `cuisines` `menu` `storefront` | plain, stable, cacheable |
| `s3` | `kyc` `door-photos` `avatars` | signed, expiring |

`ImageService` handles **every** image on this platform through one `store()`
and one `url()`. Three of the things it handles are not food:

```
kyc/...                Aadhaar, PAN, bank statements
door-photos/{userId}   a photograph of where a named customer lives
avatars/{userId}       a customer's face
```

A single bucket with a public prefix would put those one misconfigured policy
away from being readable. Two buckets make it structural: the public bucket
**cannot** contain an identity document, because nothing ever writes one there.

## The allowlist fails closed

`media.public_prefixes` lists what may be public. Anything else is private.

That direction is the whole design. A denylist would publish the next
directory somebody adds without thinking about buckets — and the first two
candidates on this platform are a customer's home and a customer's face. With
an allowlist, the cost of forgetting is a signed URL: the slower thing we
already had.

`PublicMediaTest` asserts this directly, including for directories that do
not exist yet:

```
a directory nobody listed is private
everything that is not food stays private
nothing is public until the bucket is configured
```

## Rollout order, which matters

The code is safe to deploy **before** the bucket exists. With
`MEDIA_PUBLIC_BUCKET` unset, `isPublic()` returns false for everything and
every object is signed from the private disk, exactly as before.

Getting this out of order serves URLs for objects that have not been copied
yet, which is a broken image on a customer's screen.

1. **Deploy the code.** Nothing changes yet.
2. **Create the bucket** — `nexmile-media-prod`, same region
   (`ap-southeast-1`). Block all public access **on**; CloudFront reads it
   through an Origin Access Control, not through a public bucket policy.
3. **Create the CloudFront distribution**, origin = that bucket, OAC, and let
   it write the bucket policy for you. Compress objects automatically: on.
4. **Set `MEDIA_PUBLIC_BUCKET`** and run the copy, dry first:

   ```bash
   sudo -u www-data HOME=/tmp php artisan nexmile:media-publish --dry-run
   sudo -u www-data HOME=/tmp php artisan nexmile:media-publish
   ```

   It copies rather than moves; the private originals stay. It iterates the
   allowlist rather than the bucket, so `kyc/` is not skipped by a check that
   could be inverted — it is never named.

5. **Set `MEDIA_PUBLIC_URL`** to the CloudFront domain, `config:cache`,
   reload. Only now do URLs change.

Step 4 must report **zero failures** before step 5. A missing object is a
broken image.

## Why the server cannot do steps 2 and 3

The EC2 instance role has S3 access and nothing else — `cloudfront:ListDistributions`
returns `AccessDenied`. Creating the distribution is console work, or an IAM
change first. S3 is permitted, so the copy in step 4 runs fine from the server.

## Still outstanding

**`categories/` is 41.9 MB across 23 files — 1.8 MB each.** There is a
`categories` variant configured at 600px, so these are uploads that predate
the variant system and were never re-optimised. Serving a 1.8 MB image to
draw a category card is worse than anything this document fixes, and putting
it behind a CDN makes it cheap to serve while remaining slow to load the
first time. Re-optimising the existing objects is its own job.
