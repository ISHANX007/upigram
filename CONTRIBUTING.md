# Contributing to Upigram

Thanks for helping! Small, focused pull requests are easiest to review.

## The most wanted contribution: mail presets

Upigram can read any UPI app or bank that mails you on every payment received, once it has a preset for that mail. See [presets/README.md](presets/README.md). A good preset PR has:

- the JSON file in `presets/`,
- a **made-up** sample of the mail text in the PR description (change the name, UPI IDs, amounts and UTR; never paste a real mail with real data),
- a note that *Admin > Mails > Test a mail* says "This mail is valid" with your real mail.

## Code

- PHP 7.3 compatible: no arrow functions, no typed properties, no `match`, no `str_contains`, no named arguments.
- No new Composer packages. Everything must run on plain shared hosting.
- Keep money logic in database transactions (`db_tx`) with a ledger line for each balance change.
- Every admin form needs `csrf_field()` and every POST handler `csrf_check()`.
- Never log or show tokens, passwords or full mail bodies.

## Run the tests

```bash
bash tests/run.sh
```

It installs a fresh copy in a temp folder, starts PHP's built-in server and a fake Telegram API, and runs the payment, security and admin checks. You need PHP 7.3+ with pdo_sqlite, and curl. GitHub Actions runs the same tests on PHP 7.3 to 8.4.

## Pull requests

1. Fork, make a branch, commit.
2. `bash tests/run.sh` passes.
3. Explain what changed and how you tested it. Screenshots help for admin panel or bot changes.

By contributing you agree that your work is released under the MIT license.
