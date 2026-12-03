# callatlas

A free, self-hosted HTTP API for amateur radio callsign and prefix lookup.

- No registration or API key.
- Every lookup runs offline against a local, versioned SQLite dataset.
- Worldwide DXCC entity coverage comes from AD1C's Country Files.
- Verified regional coverage, from versioned rule files with cited sources, exists for:
  - **Austria:** all nine Bundesländer;
  - **Canada:** provinces and territories.

```
GET /api/v1/lookup?q=OE7ABC      → Austria · Tirol
GET /api/v1/lookup?q=DL/OE6XYZ/P → operating Germany; home Austria · Steiermark
```

- **Limits:** a recognized prefix does not prove that a callsign is issued or active. Coordinates
  are entity or prefix centres, never a station's QTH. callatlas stores no operator names, addresses
  or other personal data.
- **Docs:**
  - [docs/openapi.yaml](docs/openapi.yaml): the API;
  - [docs/DATA_SOURCES.md](docs/DATA_SOURCES.md): sources, licenses and how to add a country;
  - [docs/COVERAGE.md](docs/COVERAGE.md): what is covered and what isn't;

## Public instance

A free public instance runs at **https://callatlas.deploynest.at**. Use it from scripts, logging
software and web pages; CORS is open, and there is no key and no sign-up.

```sh
curl -s 'https://callatlas.deploynest.at/api/v1/lookup?q=W1AW'
```

### Fair use and rate limits

| Scope | Limit |
|---|---|
| Per client address (IPv6: per /64) | 300 requests per 5 minutes |
| Per network (IPv6: per /48, IPv4: per /24) | 3000 requests per 5 minutes |
| All clients together | a high safety limit that protects the server |

- Every request counts, including `304`, `400` and `OPTIONS`.
- Over a limit you get `429` with a `Retry-After` header in seconds. Wait that long; don't retry in
  a loop.
- Responses carry `Cache-Control` and an `ETag` tied to the dataset version, which changes at most
  daily. Cache them and revalidate with `If-None-Match`.
- Look up each prefix once rather than every callsign where you can.
- For bulk work such as importing a contest log, resolve locally from AD1C's
  [cty.csv](https://www.country-files.com/) (same data, same license) or run your own instance,
  instead of calling the API thousands of times.
- Abusive traffic may be blocked without notice.

### Terms

- callatlas is a free, non-commercial service, provided as is, without warranty of any kind. It
  may change, be rate-limited or be discontinued at any time.
- Results are derived from third-party data. They say nothing about where a station actually is
  or whether a callsign has been issued. Don't rely on them for safety-critical or legal purposes.
- Data licenses are listed at `/api/v1/dataset` and under [License](#license). Canadian region
  data may not be redistributed commercially without ISED's permission.

### Privacy

- The callsigns you look up are not logged.
- The access log keeps no query strings and masks client addresses to /24 (IPv4) or /48 (IPv6).
  It is rotated at 20 MB, and rotated files are deleted after 7 days.
- For rate limiting, the API stores a keyed hash of your address (IPv6: of your /64) and of your
  network, never the address itself. The hash is deleted within about 10 minutes, once its window
  is over.
- No cookies, no accounts, no tracking.

## Endpoints

| Endpoint | Purpose |
|---|---|
| `GET /api/v1/lookup?q=…` | Look up a prefix (`OE`, `OE2`), a callsign (`OE5ABC`) or a compound call (`DL/OE6XYZ/P`, `W1ABC/KH6`, `OE3ABC/1`) |
| `GET /api/v1/dataset` | Dataset version, sources with licenses and attribution, coverage |
| `GET /healthz` | `200 {"status":"ok"}` when the active dataset is readable |

All endpoints:

- answer `GET` and `HEAD`;
- send `Access-Control-Allow-Origin: *`, but never allow credentials;
- send an `ETag` tied to the dataset version.

Status codes:

| Code | Meaning |
|---|---|
| `200` | matched or ambiguous |
| `404` | unmatched |
| `400` | malformed input, with a JSON error code |
| `429` | rate limited, with `Retry-After` |
| `503` | no dataset available |

### Result in short

| Field | Meaning |
|---|---|
| `status` | `matched`, `ambiguous` (see `alternatives`, at most 5) or `unmatched` |
| `operating` | Where the station operates: `label`, `country` (name, ISO 3166-1), `dxcc` (name, ADIF number), `region` (name, type, ISO 3166-2 code, basis, source), continent, CQ/ITU zone, UTC offset, `coordinates` (with `scope`, always `is_station_location: false`) |
| `home` | The home callsign's location for portable or foreign-prefixed calls, otherwise `null`. Its region is never copied to `operating`. |
| `callsign_assignment` | `unverified` for callsigns (`null` for prefixes) |
| `sources`, `dataset.version` | What the answer is based on |

Unknown values are `null`.

- For a partial prefix, only the values shared by every possible match are filled in. `K` is
  ambiguous because KH6, KL7 and others are inside it.
- `OE8ABC/P` keeps Kärnten as the home region, but the operating region is `null`.
  `OE8ABC/3` operates in Niederösterreich (AFV § 22).

## curl examples

```sh
B=https://callatlas.deploynest.at

curl -s "$B/api/v1/lookup?q=OE"                    # Austria, region null
curl -s "$B/api/v1/lookup?q=oe2"                   # Austria · Salzburg
curl -s "$B/api/v1/lookup?q=OE9XYZ"                # Austria · Vorarlberg, callsign_assignment "unverified"
curl -s "$B/api/v1/lookup?q=DL/OE1ABC/P"           # operating Germany, home Austria · Wien
curl -s "$B/api/v1/lookup?q=G4ABC/MM"              # operating: no DXCC entity (maritime mobile)
curl -s "$B/api/v1/lookup?q=K"                     # ambiguous, up to 5 alternatives
curl -s "$B/api/v1/lookup?q=OE4ABC/DL1ABC"         # ambiguous slash notation
curl -s -o /dev/null -w '%{http_code}\n' "$B/api/v1/lookup?q=OE&q=DL"   # 400 duplicate_parameter
curl -sI "$B/api/v1/lookup?q=OE2"                  # ETag, Cache-Control, X-Dataset-Version
curl -s -H 'If-None-Match: <etag from above, e.g. W/"…">' -o /dev/null -w '%{http_code}\n' "$B/api/v1/lookup?q=OE2"   # 304
curl -s "$B/api/v1/dataset" | head -c 600          # sources, licenses, coverage
```

Shell tip: `jq '.operating.label, .home.label'` shows the two display strings.

## Running locally

Requirements: PHP 8.4 or newer with `pdo_sqlite` (and `curl` for `update`). Nothing else: no
Composer, no other services.

```sh
# State directory outside the repository
mkdir -p /tmp/callatlas/db /tmp/callatlas/ratelimit
printf 'state_dir = "/tmp/callatlas"\n' > /tmp/callatlas.ini
export CALLATLAS_CONFIG=/tmp/callatlas.ini

php cli/callatlas build          # build and activate a dataset from the bundled data/cty/cty.csv (offline)
php cli/callatlas verify         # known lookups from data/golden.json
php cli/callatlas status         # active dataset and those kept for rollback
php cli/callatlas update         # download cty.csv from country-files.com, validate, activate
php cli/callatlas rollback       # back to the previous dataset
php cli/callatlas coverage > docs/COVERAGE.md

php -S 127.0.0.1:8080 public/index.php
curl -s 'http://127.0.0.1:8080/api/v1/lookup?q=VE3ABC'

php tests/run.php                # all tests; "php tests/run.php Api" runs a subset
php tools/loadtest.php http://127.0.0.1:8080 2000 8
```

## Layout

| Path | Contents |
|---|---|
| `public/index.php` | The only file in the web root |
| `src/` | API, query parser, resolver, rate limiter, importer (`src/Import/`) |
| `cli/callatlas` | Command-line tool for build, update, rollback, status, verify and coverage. Not reachable over HTTP. |
| `data/` | Bundled cty.csv with its license, the ISO country map, region rules, known lookups |
| `deploy/` | systemd units, PHP-FPM pool, Caddy site block, config |
| `tests/` | Test runner and tests (no PHPUnit needed) |
| `tools/loadtest.php` | Load generator for localhost |

## Attribution

- **Prefix data:** Country Files by Jim Reisert AD1C, https://www.country-files.com/. Used under the
  permission notice in [data/cty/copyright.txt](data/cty/copyright.txt), which must accompany the data.
- **Austrian regions:** Amateurfunkverordnung, BGBl. II Nr. 126/1999 idF BGBl. II Nr. 61/2023, § 5,
  via RIS (https://www.ris.bka.gv.at/).
- **Canadian regions:** reproduced for non-commercial purposes from "RIC-9 — Call Sign Policy and
  Special Event Prefixes, Issue 2 (Provisional), October 2005" by Innovation, Science and Economic
  Development Canada. This reproduction is a copy of the version available at
  https://ised-isde.canada.ca/site/spectrum-management-telecommunications/en/node/314.

## License

The code, `data/countries.csv` and `data/golden.json` are under the MIT license with the
[Commons Clause](https://commonsclause.com/) (see [LICENSE](LICENSE)):

- You may use, copy, modify and redistribute them, including inside your own products.
- You may not sell them: no selling copies, and no paid product, hosting or support service whose
  value comes entirely or substantially from callatlas.
- Keep the license notice, including the Commons Clause, with every copy.

Because of the resale restriction, this is source-available, not open source in the OSI sense.

The other data files keep their own terms:

| Path | Terms |
|---|---|
| `data/cty/` | AD1C's MIT-style permission notice in [data/cty/copyright.txt](data/cty/copyright.txt); keep it with any copy |
| `data/regions/at.json` | Austrian legal text, not protected by copyright (§ 7 UrhG); taken from RIS, whose data is published under CC BY 4.0 |
| `data/regions/ca.json` | ISED terms: non-commercial reproduction only; commercial redistribution needs ISED's permission |

Details: [docs/DATA_SOURCES.md](docs/DATA_SOURCES.md).
