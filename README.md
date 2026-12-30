# GitMap

Paste a git repository URL, get a chart of when the work happens:
a GitHub-style contribution calendar, a day-by-hour heatmap, hour/weekday
totals, and hover tooltips. One interactive HTML page, no build step, no
dependencies beyond PHP and git.

## Usage

Open `index.php` and paste a URL, or link directly to a result:

    https://your.host/gitmap/github.com/owner/repo

Links look like the repo path itself: the schema is stripped from the URL
and reattached server-side. The older query form keeps working too:

    https://your.host/gitmap/?url=https://github.com/owner/repo

Pretty paths need the bundled `.htaccess` (Apache). On nginx or other
servers, the `?url=` form works everywhere, and `index.php/<repo-url>`
works wherever PATH_INFO is enabled.

The server does a blobless clone:

    git clone --filter=blob:none --no-checkout --single-branch <url>

so only commit metadata is downloaded (a few hundred KB to a few MB); no
project files ever hit the disk. The clone is parsed with `git log`, deleted,
and the result is cached for 2 hours per URL.

## Requirements

- PHP 8.0+ with `proc_open` enabled (not in `disable_functions`)
- the `git` binary on the server
- a writable temp directory (and, ideally, a writable directory next to
  `index.php` for the result cache; falls back to the system temp dir)

That's it. Deploy by uploading `index.php` (plus the `.htaccess` if you
want pretty paths; without it the `?url=` form still works).

## What you get

- **Stats cards**: commits, committers (distinct author emails, for the
  selected period), active days, active hours, hours per active day,
  busiest day, peak hour, commits per day
- **Contribution calendar**: one square per day, darker = more commits;
  click a day to jump to its hour-by-hour row
- **Hour-by-hour heatmap**: one row per day, one column per hour
  (author-local time)
- **Totals**: commits by hour of day and by weekday
- **Year chips**: repos spanning multiple years get a year switcher with
  per-year commit counts; the stats, calendar, and charts all follow the
  selection, and the chosen year is kept in the URL hash so shares reopen
  on it
- **Refresh**: each chart page has a Refresh link (`?refresh=1`) that
  re-fetches from the repository, skipping the cache and overwriting it

Long histories are handled gracefully: year chips split the view by year,
the calendar scrolls horizontally, and the "All" hour grid renders the most
recent 1,500 days (stats still cover everything). Histories longer than that
open on the most recent year by default.

## Configuration

Constants at the top of `index.php`:

| Constant        | Default  | Meaning                                        |
|-----------------|----------|------------------------------------------------|
| `CLONE_TIMEOUT` | 120      | seconds allowed for `git clone`                |
| `LOG_TIMEOUT`   | 30       | seconds allowed for `git log`                  |
| `CACHE_TTL`     | 7200     | seconds a result stays cached (0 disables)     |
| `MAX_COMMITS`   | 300000   | refuse histories larger than this              |
| `BLOCK_PRIVATE` | true     | SSRF guard: refuse internal/private addresses  |
| `GRID_MAX_DAYS` | 1500     | hour-grid rows rendered (most recent N days)   |

## Notes

- Public repos only; the server has no credentials. Private repos fail with
  a friendly message instead of hanging (`GIT_TERMINAL_PROMPT=0`).
- URLs are validated against an allowlist (`https://`, `http://`, `git://`,
  `ssh://`, `git@host:path`) and commands are run without a shell, so there's
  nothing to inject.
- Charts use author dates in each commit's own timezone ("local time").
- The GitMap wordmark loads Fjalla One from Google Fonts. If that request
  is blocked, the system font stack takes over and nothing else changes.

## Community

- [CONTRIBUTING.md](CONTRIBUTING.md): how to report bugs, suggest features, and send pull requests
- [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md): Contributor Covenant

The privacy policy and terms of use are built into the app itself:
`?page=privacy` and `?page=terms`, linked from the footer and the form.

## Disclosure

Written mostly with Muse-Glimmer-1.5.

## License

MIT. See [LICENSE](LICENSE).
