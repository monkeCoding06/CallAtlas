# Data sources

Every lookup runs offline against a SQLite database built from the files in `data/`.
Only `cli/callatlas update` contacts the network, and only the URL listed below.
Each source was checked for three things before use: local use, serving results through
a free public API, and redistributing the raw or derived data (this repository and the
built database). Terms were read on 2026-12-03.

## Sources in the public build

### AD1C Country Files (`data/cty/cty.csv`)

- **What it covers:** worldwide. 340 DXCC entities plus 6 WAE-only entities, about 4,800 prefixes and
  4,000 exact-callsign exceptions. Per entity: name, ADIF DXCC entity number, continent, CQ zone,
  ITU zone, a representative latitude/longitude and a UTC offset. Prefix and callsign entries may
  override the zones, continent, coordinates or offset.
- **What it does not cover:** regions within a country, whether a callsign is issued, and station locations.
- **URL:** https://www.country-files.com/cty/cty.csv. The updater downloads only this URL,
  over HTTPS without redirects, with a 2 MiB limit and a 60 s timeout.
- **Version:** the release date in the `=VERyyyymmdd` marker. The bundled copy is `VER20261130`
  (release CTY-3639, 30 November 2026). The SHA-256 of each build input is stored in the database.
- **Terms:** an MIT-style permission notice (https://www.country-files.com/copyright/, also shipped
  as `copyright.txt` in the release zip) grants "use, copy, modify, merge, publish, distribute,
  sublicense, and/or sell" on condition that the notice is included. The notice is reproduced
  verbatim in `data/cty/copyright.txt` and must ship with any copy of the data or a database built from it.
  - The notice's copyright line names no holder. The files are published by Jim Reisert AD1C.
  - Credit is not required beyond keeping the notice. We give it anyway.
- **Attribution:** "Prefix data: Country Files by Jim Reisert AD1C, https://www.country-files.com/".
- **Why cty.csv and not cty.dat:** the CSV variant carries the ADIF entity number. The format is
  otherwise the same as cty.dat (https://www.country-files.com/cty-dat-format/), including
  West-positive longitudes and inverted UTC offsets, which the importer flips.

### ISO 3166-1 country map (`data/countries.csv`)

- **What it covers:** for each ADIF entity number, the ISO 3166-1 alpha-2 entry whose territory
  contains the entity, with an English short name. 331 of 340 DXCC entities are mapped.
- **Gaps:** a row with an empty code is deliberate, and its note column says why. The unmapped
  entities are:
  - disputed areas (Spratly Islands, Scarborough Reef);
  - Kosovo, which has no official ISO code;
  - international organisations (ITU HQ, UN HQ, Sovereign Military Order of Malta);
  - Market Reef, an island divided between Finland and Sweden;
  - the UK Sovereign Base Areas on Cyprus;
  - Guantanamo Bay.
- **Source and terms:** written for this project. The codes are facts from ISO 3166-1
  (https://www.iso.org/iso-3166-country-codes.html), with no ISO text reproduced. The file can be
  redistributed with this project.
- **Rule:** a country is reported only where the containing ISO 3166-1 entry is clear. Antarctic
  entities map to `AQ`, which ISO lists as an area, not a country.

### Austrian call areas (`data/regions/at.json`)

- **What it covers:** all nine Bundesländer, from call digits OE1–OE9.
- **Source:**
  - Amateurfunkverordnung (AFV), BGBl. II Nr. 126/1999, last amended by BGBl. II Nr. 61/2023.
  - § 5 Abs. 1–2, https://www.ris.bka.gv.at/eli/bgbl/ii/1999/126/P5/NOR40102468
  - § 22 Abs. 2–3, https://www.ris.bka.gv.at/eli/bgbl/ii/1999/126/P22/NOR40102473
- **Meaning:** § 5 Abs. 1 says the digit names the Bundesland of the station's fixed location
  given in the license ("feste Standort"), so the API reports `basis: fixed_station_location`.
  - § 22 Abs. 2: for mobile or portable operation the licensee appends `/digit` of the Bundesland
    they are operating in. `OE3ABC/1` is therefore Wien, and the API reports it.
  - `/P` or `/M` may be used instead and name no Bundesland, so the operating region is `null`.
  - § 22 Abs. 3 defines `/MM` and `/AM`.
  - § 5 Abs. 3 assigns OE0 to stations outside any state territory, so OE0 is not mapped.
- **Terms:** § 7 Abs. 1 UrhG says laws and ordinances are not protected by copyright. RIS data is
  offered under CC BY 4.0 (https://ris.bka.gv.at/UI/Ogd.aspx), and we attribute RIS. Only the
  BGBl. publication is authentic.
- **Subdivision codes:** ISO 3166-2:AT (AT-1 … AT-9), as listed in Debian's iso-codes package.
  The ISO numbering is alphabetical and differs from the call digits (OE2 Salzburg is AT-5).

### Canadian call areas (`data/regions/ca.json`)

- **What it covers:** all 10 provinces and 3 territories via VE1–VE9, VA1–VA7, VO1–VO2 and VY0–VY2.
- **Source:** ISED RIC-9, Call Sign Policy and Special Event Prefixes, Issue 2 (Provisional),
  October 2005, section 1.2 and Table I. https://ised-isde.canada.ca/site/spectrum-management-telecommunications/en/node/314
- **Meaning:** section 1.2 says the prefix is based on where the applicant resides, and a licensee
  who moves to another prefix area must apply for a new call sign. The API therefore reports
  `basis: licensee_residence`. That is a residence, not necessarily the station location, and RIC
  circulars "have no status in law". `digit_suffix_gives_operating_region` is false: RIC-9 defines
  no `/digit` portable rule, so `VE3ABC/2` gets no operating province.
- **Deliberately not mapped:**
  - VE0, for vessels in international waters;
  - VY9;
  - the special-event prefixes (CF, CG, CJ, CK, CY, CZ, VB, VC, VD, VG, VX, XJ–XO).
- **Terms:** the ISED terms and conditions (https://ised-isde.canada.ca/site/ised/en/terms-and-conditions)
  allow non-commercial reproduction if the reproducer:
  - takes due care that the reproduction is accurate;
  - gives the full title of the material and its author;
  - says that it is a copy of the version available at the source URL.

  Reproduction "for the purposes of commercial redistribution" needs ISED's permission.
  callatlas is a free, non-commercial service, and the `license` field of the rule file (also
  returned by `/api/v1/dataset`) carries the title, author and source URL.
  - **Open question:** a commercial app that republishes the Canadian regions it gets from the API
    might fall under the commercial clause. It is also arguable that a 21-row prefix-to-province
    table is not protected at all. This was not resolved; ask ISED if it matters to you.
  - **If you reuse `data/regions/ca.json` commercially, check ISED's terms first.**

## Evaluated and excluded

| Source | Reason |
|---|---|
| ARRL DXCC list | "available for one's personal use … ARRL permission is required for use of this list for other than one's personal use". Not used; cty.csv already has the ADIF entity numbers. |
| ADIF specification (adif.org) | No license statement found. Not needed, because the entity numbers come from cty.csv. |
| Australia (ACMA) | The digits only show the state at first issue. ACMA (as quoted by WIA) says they "are not regulatory requirements" and licensees moving interstate keep their call sign. ACMA's own license could not be checked. |
| United States (FCC) | Call areas are not tied to the current state: calls are kept after moving and vanity calls come from groups by license class. FCC pages were not reachable for verification. |
| Germany (BNetzA) | The Rufzeichenplan (Vfg. 15/2025) maps prefixes and digits to license class and purpose, not to a Land. |
| Japan (MIC) | A move to another bureau's area does lead to a new call sign. But no official digit-to-area table was found, only unofficial ones, and each area spans several prefectures. MIC reuse terms were not checked. |
| New Zealand (RSM, PIB 46) | ZL1–ZL4 are listed only as "Amateur", with no district. ZL7–ZL9 are already DXCC entities. |
| Spain (Orden IET/1311/2013) | The digit is the residence district at the time of grant (Art. 27.2), and districts group provinces across autonomous communities. |
| Callbooks (QRZ.com, HamCall, national databases) | Not used. They hold operator names and addresses (personal data), and their terms forbid this kind of reuse. callatlas stores no personal data. |

## Adding a country

Region rules are data files. Adding a country does not require any PHP change.

1. Find an official source that ties call prefixes to subdivisions. Check that it still applies
   to current licenses (not only at first issue) and that its terms allow redistribution and use
   in a free public API. If either is unclear, don't add the country; document it in the table above.
2. Create `data/regions/<iso-code>.json` with exactly these keys:

   ```json
   {
     "id": "xx",
     "country": "XX",
     "dxcc_entities": [123],
     "version": "YYYY-MM-DD",
     "region_type": "state",
     "basis": "fixed_station_location",
     "digit_suffix_gives_operating_region": false,
     "source": { "title": "", "publisher": "", "url": "https://…", "provision": "", "license": "", "retrieved": "YYYY-MM-DD" },
     "notes": "What is deliberately not mapped and why.",
     "rules": [ { "prefix": "XX1", "name": "Region name", "subdivision_code": "XX-AB" } ]
   }
   ```

   - `dxcc_entities` uses ADIF entity numbers.
   - `basis` is `fixed_station_location` or `licensee_residence`.
   - A rule prefix matches when the callsign starts with it and the next character is a letter or
     the end. So `OE2` matches `OE2FOX` but not `OE20ABC`.
   - `subdivision_code` must be the ISO 3166-2 code of the region.
3. Add the country's examples to `data/golden.json` and to `tests/ResolverTest.php`. Then run
   `php tests/run.php` and `cli/callatlas build`, and regenerate `docs/COVERAGE.md` with
   `cli/callatlas coverage > docs/COVERAGE.md`.
4. Bump `version` whenever you change a rule file. The dataset version and the API's ETag change with it.

## Updating cty.csv

Replace `data/cty/cty.csv` as a whole with a new release; never edit it by hand. Then run the
tests. On the server, `cli/callatlas update` does the same from the approved URL without changing
the repository.
