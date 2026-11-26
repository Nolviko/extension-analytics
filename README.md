# Analytics for Nolviko

Official [Nolviko](https://github.com/Nolviko/nolviko) extension: the forum's own visitor statistics, without
outside services, cookies or stored IP addresses. **Admin → Extensions → Statistics**.

## What you see

- Page views, visitors, pages per visitor, share of member views and crawler views — today, 7 days, 30 days,
  12 months.
- Page views per day, busiest weekdays and hours (SVG charts with a data table for screen readers).
- Most read pages (with their titles), referring sites, devices (phone, tablet, computer).
- Search engines and crawlers (Googlebot, Bingbot, YandexBot, AI crawlers, SEO tools, social previews, ...),
  never counted as visitors.
- Forum activity from the forum itself: threads with most replies in the period, most viewed threads of all time,
  new members, threads and posts.
- CSV export of the daily numbers.

## How it counts

- A small script (with the page's CSP nonce) sends one request per page view after the page has loaded; guest pages
  stay in Nolviko's render cache.
- A visitor is a hash of a daily random salt, the address and the browser; the salt changes every day and the old
  one is deleted, so visitors cannot be followed across days or turned back into an address. Do Not Track and
  Global Privacy Control are respected (the view is counted, the visitor is not).
- Each view is one INSERT into an append-only table — no counter row that every visit updates. The first view of a
  new day rolls up the finished days into small daily tables (no cron) and deletes their raw rows.
- Administrators are not counted by default; the admin area never is. Retention is a setting (default 400 days).

Crawlers that do not run page scripts (most of them) are not seen; server-side crawler logs are out of scope.

## Installation

1. Download `nolviko-ext-nolviko-analytics-<version>.zip` and copy its SHA-256.
2. **Admin → Extensions → Upload**, choose the ZIP and confirm. Enable it.

Requires Nolviko with extension API 1.4 or newer. For Google Analytics use the separate `nolviko/google_analytics`
extension; both can run together.

## Development

```bash
php <nolviko-dev-vendor>/bin/phpunit --bootstrap <nolviko-dev-vendor>/autoload.php tests
```

## License

[Apache License 2.0](LICENSE), like Nolviko itself.
