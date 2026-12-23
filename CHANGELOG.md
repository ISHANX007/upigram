# Changelog

## 1.0.0 (2026-12-23)

First public release.

- Telegram bot with UPI QR codes and a wallet (balance, history, ledger).
- Automatic capture with unique paise, no UTR needed. Exact amount + UTR mode, or let the user choose.
- Reads payment mails over IMAP (own client, no php-imap) or cPanel email piping. DKIM/DMARC and sender checks.
- Many UPI IDs with weighted rotation, daily limits and health checks.
- Share a QR with a Telegram link; a friend can pay it.
- Optional withdrawals paid by hand from the admin panel (off by default).
- Admin panel: orders, users, payouts, UPI accounts, payment mails with "Test a mail", CSV export, activity log, optional Telegram login code.
- Mail format presets (`presets/*.json`), FamApp included.
- Signed JSON callbacks and `start=pay_<amount>` deep links for using it as a gateway.
- PHP 7.3 to 8.4, SQLite, no Composer. End-to-end tests in `tests/run.sh`.
