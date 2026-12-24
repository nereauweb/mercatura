# 07 — Personal data

What the core keeps about people, and the tools an installation has to answer
them (GDPR: consent, access, erasure). The legal texts, the retention periods
and the choices marked "controller" belong to the installation's owner, never
to the core.

## 1. Where the data are

`config/content_tables.php` declares, for every table, whether it holds
personal data (`structure_only`). `App\Support\Privacy\DataSubject` says which
rows of those tables belong to one person. Two tests keep them honest:
`ContentTablesTest` fails for a table declared nowhere, `CustomerDataTest`
fails for a personal table that the export and the erasure do not know.

Outside the database: the files of orders, artwork and reports (private
disks), the application logs, and the services an installation uses for the
newsletter, the mails and the payments.

## 2. Consents

`consents`: one row per consent given, never updated. User (when there is an
account), email, type (`privacy`, `terms`, `newsletter`), version of the text,
form, IP address, time. Written by `RecordConsents` from:

| Form | source | types |
|---|---|---|
| Registration page | `registration` | privacy, terms, newsletter if ticked |
| Registration in either checkout | `checkout_registration` | the same |
| Order confirmation, either checkout | `order` | privacy, terms |
| Quotation page | `quotation` | privacy, newsletter if ticked |
| Quick quote | `quick_quote` | the same |

The version comes from `MERCATURA_PRIVACY_VERSION` and
`MERCATURA_TERMS_VERSION`: set them when the text is published and change them
with it. Empty: the consent is stored without a version and the customer
record says "non indicata".

The contact form keeps its flags on the `messages` row, as before; the
newsletter page hands the address to the provider and stores nothing.

## 3. Export

Customer record → "Esporta dati" (`ExportCustomerData`, administrators): a ZIP
with `dati.html` to read, `dati.json` with the same content, and the files the
person sent. Quotations and messages sent without logging in are found by
email: the addresses of the account and of the profile, and those the account
had when it registered or ordered. The site verifies none of them, so whoever
answers a request checks who is asking; the erasure dialog lists the addresses
used. An address that is another account's login is never used, and rows tied
to another account are never touched. Internal notes are included: they are data about the person.
No password hash, no token.

## 4. Erasure

Customer record → "Cancella dati" (`EraseCustomerData`, administrators). The
dialog counts what goes and what stays and asks to type a word.

- **Goes**: account, roles, tokens, addresses, messages and reports with their
  attachments, quotations (binned ones too), order attachments and artwork,
  delivery notes of the orders, newsletter subscription at the provider.
- **Stays**: the orders with lines, amounts and delivery place, and of the
  customer only what an invoice needs (name, company, tax codes, PEC and SDI
  code, billing address). No account, email or phone. `customers.erased_at`
  marks the row, which can no longer be edited.
- **No orders**: the customer row goes too.
- **Refused** while an order is open (it could not be delivered) and for an
  administrator's account.
- **Consents**: pseudonymised, i.e. type, version, form and time stay, with an
  HMAC of the address (key: `APP_KEY`) in place of email, account and IP. It
  lets the shop show that a consent was given when the person names the
  address, and says nothing otherwise. **If `APP_KEY` is changed, the hashes
  already written can no longer be compared**: keep the old key, off the
  server, for as long as those consents matter. `MERCATURA_CONSENTS_AFTER_ERASURE=delete` keeps nothing.
  Controller's choice.

The rows go in one transaction and the files after it: if something fails
half way nothing is lost. What cannot be done from here is told to the
administrator: files the disk refused to delete (listed in `laravel.log`), a
newsletter provider that did not answer, a customer left at the payment
provider.

`laravel.log` records that it was done, by which administrator, on which
customer id, and the counts.

Not covered: quotations sent while logged in but with another address
(nothing ties them to the account); people with no customer record (a guest who only sent a
quotation or a message: there is no customer page to start from, and deleting
a quotation in the panel only bins it), lines already in the logs, reports
already forwarded to a helpdesk, backups.

## 5. Retention

`MERCATURA_RETENTION_{ACCOUNTS,ORDERS,QUOTATIONS,MESSAGES,CONSENTS}` in months,
empty until the owner decides. They are only declared: nothing is deleted
automatically on them yet. Report attachments have their own, active, limit
(`docs/06_USER_REPORTS.md`).
