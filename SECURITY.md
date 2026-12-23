# Security policy

Upigram decides when a user's payment counts, so security reports are taken seriously.

## Reporting a vulnerability

Please do **not** open a public issue. Use GitHub's private reporting:
[Report a vulnerability](https://github.com/ISHANX007/upigram/security/advisories/new).

Include the version, steps to reproduce, and what an attacker could do. You will get an answer within a few days.

Especially interesting: ways to get a payment credited without paying (fake or replayed mails, UTR reuse, race conditions), ways into the admin panel, and ways to read the database or `app/config.php` from the web.

## Keeping your install safe

- Keep **Security check: mail must pass DKIM/DMARC** turned on. Never add a public mail service (gmail.com, outlook.com…) as an allowed sender.
- Use a separate mailbox, or a Gmail App Password used only by Upigram.
- Use https. Telegram webhooks need it anyway.
- Turn on the Telegram login code for the admin panel (Settings > Telegram).
- Check that `https://your-site/upigram/app/config.php` and your data folder can't be downloaded (the admin home page warns you if the data folder is open).
- If your bot token leaks, revoke it in @BotFather (`/revoke`) and paste the new one in Settings.
