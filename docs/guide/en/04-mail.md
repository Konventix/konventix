# Mail

Konventix sends confirmations, tickets, invoices and notifications by mail.
The settings apply per brand: **Messaging › Mail settings**
(`/admin/mail-settings`), for the brand selected in the console.

## Transport

By default a brand sends through the mail server configured for the whole
instance (Helm values or `MAIL_*`). To send a brand's mail through its own
server, tick **Send through this brand’s own SMTP server** and fill in host,
port, username, password and the scheme ("Automatic", `smtp` with STARTTLS or
`smtps` with TLS). The password is stored encrypted.

## Sender

Under **Sender** set the from name, from address and optionally a reply-to
address. The from address must belong to a domain the mail server may send
for (SPF/DKIM), or mail ends up as spam.

## Sending quota

The **Sending quota** caps mail per hour and per day and reserves a share for
bulk mail, so a newsletter cannot block ticket mail. Left empty, the
instance default applies. When the quota is used up, mail waits instead of
getting lost; urgent mail is never held. Brands without their own SMTP server
share one common quota.

## Testing

**Send test mail to me** sends you a mail with exactly these settings. Check
the sender, the layout, and that it lands in the inbox rather than spam.

Mail texts are adjusted under **Messaging › Message templates**; sent messages
are listed under **Messages**.

Next: [Payments](05-payments.md).
