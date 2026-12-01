## Changelog
v 1.1.4
- [Fix] - One order and one subscription row per paid cart, also when the return page is called twice at the same time (cart lock); the same for a renewal webhook sent twice (invoice lock). UNIQUE key on the subscription handle (upgrade 1.1.4 removes old duplicates first).
- [Fix] - The stock given back for the subscription product uses the line quantity and only changes the subscription line.
- [Security] - The private API key is no longer sent to the browser in the configuration form; an empty field keeps the saved key.
- [Security] - Debug logs no longer dump full API requests and answers (no customer e-mail in the log); API errors are logged with severity Error.
- [Fix] - Frisbii API calls have a 10 s connect and 30 s total time-out, and network errors are logged.
- [Security] - _PS_VERSION_ guard in every PHP file, classes/index.php added, all template output escaped.

v 1.1.3
- [Fix] - Payment improvements
- [Fix] - Fixed the broken styling of the My Subscription menu (My account page)

v 1.3.8
- [Feature] - Added support for Prestashop 9.1.x.
- [Fix] - Fixed "Attempt to read property 'alert_emails' on null" error when saving the module configuration; standardized Reepay API error responses when cURL fails or returns invalid JSON, removed duplicate curl_exec() calls during webhook updates, and added null checks/validation for incomplete or unexpected API responses.
- [Fix] - Fixed webhook not updating on local site environments. Frisbii does not accept webhook URLs using http://localhost; a public test site should be used instead.
- [Fix] - Fixed Frisbii Payments status always showing "Not Authenticated". The authentication check previously required both account name and email, but per the Frisbii API schema only the name is required. Authentication now relies on the account name only; the email is still displayed when available but no longer affects authentication status.
- [Fix] - Fixed HTTP 500 error on the payment confirmation page caused by a race condition between the Reepay webhook and the payment confirmation redirect. Added a 5-second delay before calling orderExists() to give the webhook time to create the order, and wrapped validateOrder() in a try/catch (PrestaShopException) to prevent a fatal error when the webhook creates the order first.
- [Docs] - Updated Readme with detailed step-by-step installation guide for Prestashop.