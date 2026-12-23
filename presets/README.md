# Mail format presets

Upigram confirms payments by reading the "payment received" mail your UPI app or bank sends you. Every app writes that mail differently, so each one gets a small JSON file here. In the admin panel: **Settings > Mail check > Mail format**.

## Fields

| Field | Required | What it is |
| --- | --- | --- |
| `name` | yes | Shown in the admin panel |
| `description` | no | Which mail it reads |
| `verified` | no | `true` only after a maintainer has seen it work on real mails |
| `allowed_senders` | yes | Domains (or full addresses) the mail comes from, comma separated. Public mail services like gmail.com are refused. |
| `trusted_authserv` | no | Server that writes `Authentication-Results` (default `mx.google.com` for Gmail) |
| `regex_must` | yes | PCRE pattern that only a money-received mail matches |
| `regex_amount` | yes | Pattern whose group 1 is the amount, like `799.37` or `1,299` |
| `regex_utr` | no | Group 1 = the 12-digit UTR / UPI Ref No. |
| `regex_payer` | no | Group 1 = the payer's UPI ID |
| `regex_txn` | no | Group 1 = the app's own transaction ID |

Patterns are PHP `preg_match` patterns with delimiters and flags, like `/received\s+Rs\.?\s*([0-9.,]+)/i`. In JSON every backslash is written twice. Use `\x{20B9}` with the `u` flag for the ₹ sign. A mail needs an amount **and** a UTR to count.

## Add your app or bank

1. Copy `template.json` to `your-app.json` (lowercase letters, digits and dashes).
2. Fill in the sender domain and patterns.
3. Upload it to your `upigram/presets/` folder and load it in *Settings > Mail check*.
4. In Gmail open a real payment mail > ⋮ > **Show original** > copy all > *Admin > Mails > Test a mail*. Fix the patterns until it says **This mail is valid** and shows the right amount, UTR and payer.
5. Send a pull request with the file. Put a **made-up** copy of the mail text in the description (change the name, UPI IDs, amount and UTR). Never post a real mail.

Can't write patterns? Open a *Mail preset request* issue with a made-up sample and someone can help.
