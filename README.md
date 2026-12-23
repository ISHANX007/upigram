# Upigram

**Accept UPI payments in a Telegram bot, verified automatically. Free, self-hosted, runs on cheap cPanel hosting.**

Your user taps **Add Money**, gets a UPI QR, pays from GPay, PhonePe, Paytm or any UPI app, and taps **I have paid**. Upigram reads the "payment received" mail that your UPI app or bank already sends you, finds the right QR, and credits the user in a few seconds. No payment gateway, no fees, no KYC forms, no UTR typing.

[![Tests](https://github.com/ISHANX007/upigram/actions/workflows/ci.yml/badge.svg)](https://github.com/ISHANX007/upigram/actions/workflows/ci.yml)
![PHP 7.3 to 8.4](https://img.shields.io/badge/PHP-7.3%20to%208.4-777bb4)
![No Composer](https://img.shields.io/badge/composer-not%20needed-brightgreen)
[![MIT](https://img.shields.io/badge/license-MIT-blue)](LICENSE)

<p align="center">
  <img src="docs/bot-preview.svg" width="300" alt="Upigram bot: QR, I have paid, payment verified">
  &nbsp;&nbsp;
  <img src="docs/qr-card.png" width="250" alt="QR card made by Upigram">
</p>

> Upigram is an independent open source project. It is not made by or linked to NPCI, Telegram, Google or any bank or UPI app.

## Why

Payment gateways charge 2% and want a registered business. Plain UPI QR codes are free, but then you check every payment by hand and argue about screenshots. Upigram sits in the middle: free UPI, checked by a machine, inside Telegram where your users already are.

## How the automatic check works

1. The user asks for ₹799. Upigram adds a few **unique paise**, so the QR asks for **₹799.37**. No other open QR on that UPI ID has the same amount.
2. Your UPI app or bank mails you "You have received ₹799.37 from name@bank, UTR 1234…".
3. Upigram reads that mail over IMAP (or cPanel email piping), checks that it is **really from your app** (DKIM/DMARC must pass, the sender must be on your allow list), and matches it to the QR by amount, time and receiving UPI ID.
4. The user gets **"Payment verified"** and the money lands in their wallet. Your callback URL gets a signed webhook if you want one.

Prefer UTRs? Switch to **exact amount** mode: the QR asks for exactly ₹799.00 and the user sends the 12-digit UTR, which is checked against the mail and can be used only once. Or let the user pick each time.

## Features

| | |
| --- | --- |
| **Automatic capture** | Unique-paise matching, no UTR needed. A cron job confirms payments even if the user never taps "I have paid". |
| **UTR mode** | Exact amount + 12-digit UTR, one use per UTR, amount and time checked. |
| **Many UPI IDs** | Add several UPI IDs, each with its own mailbox. New QR codes rotate between them by weight, skip ones over their daily limit, and skip ones whose mail check is failing. |
| **Share a QR** | Share, WhatsApp and Copy link buttons. A friend opens the Telegram link and pays from their own phone; both get a message. |
| **Wallet** | Balance, full history and a ledger line for every change. Optional withdrawals (off by default) that you pay by hand from the admin panel. |
| **Payer memory** | Remembers which UPI IDs each user pays from, to settle rare clashes and to credit payments made without a QR. |
| **Admin panel** | Mobile friendly. Orders, users, payouts, UPI accounts, payment mails with a **Test a mail** tool, CSV export, activity log. |
| **Gateway mode** | Deep links like `t.me/yourbot?start=pay_499` and a signed JSON callback (`payment.success` and more) so your website or app can use it. |
| **Mail formats** | Ships with a FamApp format. Other apps and banks are one small JSON file in `presets/`. [Add yours](presets/README.md). |
| **Easy hosting** | PHP 7.3+ and SQLite. No Composer, no php-imap, no GD needed (GD only makes the QR card prettier). Web setup wizard. |

## Install on cPanel (about 10 minutes)

You need: hosting with PHP 7.3+ and SSL (https), a Telegram bot token from [@BotFather](https://t.me/BotFather), a UPI ID, and the mailbox that gets its "payment received" mails (Gmail works with an App Password).

1. Download **upigram.zip** from [Releases](https://github.com/ISHANX007/upigram/releases/latest) (or *Code > Download ZIP*).
2. cPanel > **File Manager** > `public_html` > **Upload** the ZIP > **Extract**. You get an `upigram/` folder.
3. Open `https://your-site.com/upigram/` right away. The setup wizard checks your server, asks for an admin username and password, and installs. The database is created **outside** your website folder when the host allows it.
4. **Settings > Telegram:** paste the bot token > *Test & save token* > *Connect webhook*. Put your Telegram ID in *Admin alerts* (get it from [@userinfobot](https://t.me/userinfobot)).
5. **UPI accounts > Add:** UPI ID, payee name, and the mailbox of that UPI ID. For Gmail: turn on 2-Step Verification, then Google Account > Security > **App passwords**. Press *Test mail*.
6. **Settings > Mail check:** pick your app in **Mail format**. Then open one real payment mail in Gmail > ⋮ > **Show original** > copy all > Admin > **Mails > Test a mail**. It must say *This mail is valid*.
7. cPanel > **Cron Jobs** > once per minute > paste the command shown in Settings > Mail check.
8. Send `/start` to your bot and pay yourself ₹1.

Updating later: extract the new ZIP over the old folder. Keep `app/config.php` and your data folder. The database upgrades itself.

## Mail formats (presets)

Each UPI app and bank writes its mail differently. A preset tells Upigram who the real sender is and where the amount, UTR and payer UPI ID are in the text.

| Preset | Status |
| --- | --- |
| FamApp (`presets/famapp.json`) | Patterns tested on the real mail layout. Check the sender domain of your own mail with *Test a mail*. |
| Your app or bank | [Add a preset](presets/README.md): copy `presets/template.json`, test it with *Test a mail*, open a pull request. |

You can also edit the patterns by hand in *Settings > Advanced*.

## Security

- **Fake mails are rejected.** The mail must pass DKIM/DMARC in the `Authentication-Results` header written by your mail server (Gmail: `mx.google.com`), and the sender domain must be on your allow list. Public mail services like gmail.com can't be added as a trusted sender.
- **No double spending.** Each UTR and each mail counts once. Wallet changes run in locked SQLite transactions with a ledger line each. Withdraw confirm buttons work once.
- **Limits.** UTR tries per QR and per hour, QR codes per hour, messages per minute (then muted), open QR codes per user. Block users with a reason.
- **Admin panel.** Hashed password, CSRF tokens on every form, 5 wrong logins = 15 minute block, session tied to the browser, optional login code sent to your Telegram.
- **Secrets.** The bot token and mailbox passwords are stored encrypted. `app/`, `vendor/`, `data/` and `presets/` are blocked from the web. The webhook needs Telegram's secret token; the cron URL needs a random key.
- **The bot never sends money.** It only reads mails. Withdrawals, if you turn them on, are paid by you, by hand.

Found a security problem? Please report it privately: see [SECURITY.md](SECURITY.md).

## FAQ

**Do I need a business account or a payment gateway?**
No. Upigram uses the UPI ID and the mails you already have.

**Does it work with GPay / PhonePe / Paytm?**
Your *users* can pay from any UPI app. *You* need a UPI ID whose app or bank mails you for every payment received. Pick or add its preset.

**My mails go to Outlook / Zoho / my own domain.**
Any IMAP mailbox works. Set the IMAP server on the UPI account, and set *Trusted mail server* to the name your server writes in `Authentication-Results` (the *Test a mail* result shows it). With cPanel email piping no app password is stored at all.

**Two people pay the same amount at the same time?**
The unique paise prevent that on one UPI ID. If it still happens (for example, a payment without a QR), Upigram uses the payer's UPI ID, then asks the user for the UTR, then lets you assign it in Admin > Mails.

**How fast is it?**
As fast as your mail arrives. Usually 5 to 30 seconds after payment. "I have paid" checks the mailbox right away; the cron job catches the rest.

**Can I use it in my own app or website?**
Yes. Send people to `https://t.me/yourbot?start=pay_499` and set a callback URL in Settings > Advanced. Each event is a JSON POST signed with HMAC-SHA256 in the `X-Upigram-Signature` header.

**Is there a hosted version?**
No. You host it, so your money mails stay on your server.

## Project layout

| Path | What it is |
| --- | --- |
| `install.php` | first-run setup wizard (locked after install) |
| `webhook.php` | Telegram sends updates here |
| `cron.php` | checks mailboxes and expires old QR codes |
| `pipe.php` | optional cPanel "Pipe to a Program" target |
| `pay.php` | old web links: forwards to the QR in Telegram |
| `admin/` | admin panel |
| `app/` | the code (blocked from the web) |
| `presets/` | mail formats for UPI apps and banks |
| `vendor/` | bundled QR library ([chillerlan/php-qrcode](https://github.com/chillerlan/php-qrcode), MIT) |
| `tests/` | end-to-end tests: `bash tests/run.sh` |

## Contributing

Mail presets for more apps and banks are the most useful thing you can add. Bug fixes, translations and a Hindi or Odia bot text are welcome too. See [CONTRIBUTING.md](CONTRIBUTING.md). If Upigram helps you, a ⭐ helps other people find it.

## Disclaimer

Upigram only reads payment notification mails that you receive. It does not move money, hold money or connect to any bank or UPI system. Use it only with your own UPI IDs and mailboxes. You are responsible for following the terms of your bank, your UPI app, NPCI rules, Telegram's terms and the law where you live, including tax and any limits on using a personal UPI ID for business. Do not use it for gambling, fraud or anything illegal. The software comes with no warranty (see [LICENSE](LICENSE)); test with small amounts first.

## License

[MIT](LICENSE) © 2026 Ishan Nayak
