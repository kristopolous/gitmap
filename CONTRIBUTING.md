# Contributing

Thanks for looking! GitMap is deliberately small: one PHP file, no
dependencies, no build step, so contributions stay low-ceremony.

## Ways to contribute

- **Report a bug**: open an issue with what you did, what you expected,
  and what happened (include the repo URL you charted, if relevant).
- **Suggest a feature**: for anything big, open an issue first so we can
  talk about whether it fits before you write code.
- **Fix something**: small fixes can go straight to a pull request.

## Getting set up

You need PHP (8.0+) and git. There's nothing to install:

    git clone git@github.com:kristopolous/gitmap.git
    cd gitmap
    php -S localhost:8080

Open http://localhost:8080/ and chart a repo. The `.htaccess` only matters
for pretty URLs on Apache; under the built-in server use the query form:

    http://localhost:8080/?url=https://github.com/owner/repo

## Ground rules for changes

The constraints are the point of the project, so please keep them:

- **Single file.** `index.php` stays self-contained: no Composer, no build
  step. The only external resource is the Google Fonts link for the GitMap
  wordmark; don't add others.
- **No shell.** Commands run through `proc_open` with an argv array. Keep
  it that way; never build shell strings from user input.
- **Keep the guardrails.** URL validation, the SSRF check, the timeouts,
  and the temp-dir cleanup exist for a reason. Don't weaken them.
- **No new dependencies.** Not PHP extensions, not npm packages, nothing.
- Test against at least one small repo and one large one (a repo with
  100k+ commits exercises the caps) before sending a PR.

## Style

- Match the surrounding code: plain PHP, no framework idioms.
- Commit messages: short imperative subject; explain *why* in the body when
  it isn't obvious.

## License

By contributing, you agree that your contributions are licensed under the
MIT license.