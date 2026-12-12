# SangoPOS public website

The SangoPOS public site is served by the Laravel application. The home page is `resources/views/welcome.blade.php`; the shared navigation, template assets, animations and footer are in `resources/views/public-site/layout.blade.php` and `public/sangopos-template/assets`. About, Solutions and Contact use the same Cristore reference template structure and sky-blue / dark-blue theme. Services and individual business workflow pages are not part of the public site.

Product screenshots shown on the public site are captures of the running SangoPOS dashboard, checkout terminal, inventory and sales history in `public/Assets/SangoPOS`. Uploaded business photos in `public/Assets` rotate through the home hero; the uploaded `pos.jpg` is used as a POS-equipment photo in the Home About SangoPOS section and as an illustrative checkout setup on the Solutions page. These photos are separate from the genuine SangoPOS application screenshots. The public-site stylesheet includes mobile spacing and layout rules; the public layout does not render the application preloader.

The home page's **Tools for your daily operations** section uses independently expandable and collapsible panels to describe checkout, cashier shifts, products and inventory, customers and suppliers, payments and accounting, reports, staff and branches, and the available industry workflows. Industry modules depend on the business setup and enabled SangoPOS modules.

## Navigation and actions

- **Sign in** opens a standalone role chooser: Tenant goes to `/tenant/login`, while Admin goes to `/platform-console/login`. Choosing either portal plays the lake loader before its login screen.
- **Get Started** links to Contact. Prospective customers can request onboarding by emailing `sales@sangopos.co.ke`, using the floating WhatsApp chat widget, or submitting the contact form. The form collects their selected industry, business location, and message; submissions are emailed to the configured public contact address, with replies directed to the prospective customer's email. The widget appears after 10 seconds and opens a prefilled WhatsApp chat to the configured number.
- Platform administrators continue to use `/platform-console/login`.

The configured public company contact details are:

```dotenv
PUBLIC_CONTACT_EMAIL=sales@sangopos.co.ke
PUBLIC_CONTACT_PHONE="0722 839 617"
PUBLIC_CONTACT_WHATSAPP=254751346620
PUBLIC_CONTACT_LOCATION="PO BOX 111-40100 KISUMU"
```

Keep these values in the deployment environment so the public header, footer and contact page can display them. Configure Laravel's mail transport (`MAIL_MAILER`, SMTP host, credentials and sender address) for delivery; the default `log` mailer writes messages to the application log instead of sending them.
