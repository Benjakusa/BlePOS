# SangoPOS public website

The SangoPOS public site is served by the Laravel application. The home page is `resources/views/welcome.blade.php`; the shared navigation, template assets, animations and footer are in `resources/views/public-site/layout.blade.php` and `public/sangopos-template/assets`. About, Solutions and Contact use the same Cristore reference template structure and sky-blue / dark-blue theme. Services and individual business workflow pages are not part of the public site.

Product screenshots shown on the public site are captures of the running SangoPOS dashboard, checkout terminal, inventory and sales history in `public/Assets/SangoPOS`. Uploaded business photos in `public/Assets` rotate through the home hero; uploaded POS-equipment photos appear on the Solutions page as illustrative checkout setups, separate from the genuine SangoPOS application screenshots. The public-site stylesheet includes mobile spacing and layout rules; the public layout does not render the application preloader.

## Navigation and actions

- **Sign in** links to the existing tenant login at `/tenant/login`.
- **Get Started** links to Contact. New tenant provisioning continues through the existing platform administrator workflow; the public site does not add self-registration or a contact submission backend.
- Platform administrators continue to use `/platform-console/login`.

The configured public company contact details are:

```dotenv
PUBLIC_CONTACT_EMAIL=info@lakenodetech.com
PUBLIC_CONTACT_PHONE="0722 839 617"
PUBLIC_CONTACT_LOCATION="Nairobi, Kenya"
```

Keep these values in the deployment environment so the public header, footer and contact page can display them.
