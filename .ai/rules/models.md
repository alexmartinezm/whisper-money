---
paths:
  - '{app/Models/User.php,config/mail.php}'
---

# Models

## ADMIN_EMAIL is a list, read from mail.admin_email
`User::adminEmails()` reads `mail.admin_email` (env `ADMIN_EMAIL`: comma-separated, trimmed, lowercased) and `User::isAdmin()` fails closed when it is unset or blank. Upstream reads `app.admin_email`, moved there in a PR the fork did not take: port any upstream reader onto `User::adminEmails()`, keep tests on `mail.admin_email`, and do not add `app.admin_email`.
