# Multi-tenant SMS operations

BlePOS provides one SMS console for platform communications and tenant messaging. Each approved tenant is provisioned as a Twilio subaccount; tenant campaigns use that subaccount's credentials and sender configuration. Platform campaigns use the parent account. Twilio API secrets and auth tokens are encrypted with Laravel's `APP_KEY` and are hidden from model serialization.

## Deployment setup

1. Configure a stable `APP_KEY` and a public HTTPS `APP_URL`. Do not change the application key after SMS credentials have been saved: Laravel needs it to decrypt them. The public URL is used to construct status callback URLs and must be the URL Twilio can reach.
2. Apply the database migration with `php artisan migrate --force`.
3. Seed platform permissions with `php artisan db:seed --class=PlatformRoleSeeder --force`. This grants SMS management to the super admin and platform operations administrator roles.
4. Set the existing `QUEUE_CONNECTION` to a durable asynchronous driver supported by the deployment (for example, `database` or Redis), not `sync`, and run the application's normal queue worker continuously. SMS recipients are queued individually; a worker crash can leave a recipient marked `unknown` for review, with its reserved segment balance retained. Do not configure a retry policy that resends ambiguous submissions automatically.
5. In the platform console, open **SMS Management** and save the parent Twilio Account SID, a parent-account API key SID and secret, and the parent Auth Token. The main API key is used for account management and the Auth Token is used to create child API keys and verify callbacks. Select **Test connection** before approving tenant requests.
6. Configure a platform Messaging Service SID or sender number before sending platform campaigns.

Twilio references: [API keys](https://www.twilio.com/docs/iam/api/account), [subaccounts](https://www.twilio.com/docs/iam/api/subaccounts), [Messaging onboarding](https://www.twilio.com/docs/messaging/onboarding/build-your-account), [Messaging Policy](https://www.twilio.com/en-us/legal/messaging-policy), and [Acceptable Use Policy](https://www.twilio.com/en-us/legal/aup). Outbound messages are sent through the Twilio Messages resource. A platform key can manage child accounts, while SMS sends use credentials scoped to the account that owns the sender.

The SMS module adds no new environment variables. It uses the application's existing `APP_KEY`, `APP_URL`, and `QUEUE_CONNECTION` settings; credentials are saved encrypted from the platform console.

## Tenant activation and sender setup

1. A tenant owner submits an activation request from **Tenant → SMS** with the business use and expected message type.
2. A platform administrator reviews the request and approves it. BlePOS provisions or reuses one Twilio subaccount for the tenant, then creates a child API key and Messaging Service.
3. Add an approved sender number to the tenant's Twilio Messaging Service in Twilio Console. Enter the resulting Messaging Service SID in the tenant account row under **SMS Management**. A direct E.164 sender number can be saved instead when appropriate.
4. Allocate segment credits to the tenant wallet. The platform credit form requires a reason; duplicate submissions with the same form key do not allocate twice.

Subaccount provisioning does not buy or register a sender number. Sending remains unavailable until Twilio has a sender attached and the platform administrator has saved the Messaging Service SID or sender number. Twilio bills the parent account for subaccount usage; the BlePOS wallet is an internal segment allowance and does not collect money or represent a currency balance.

## Sending and consent

- Tenants can import contacts by CSV or add them individually. Platform contacts are added individually.
- Contact creation requires an explicit consent purpose and source. Campaigns only use opted-in contacts in the selected account scope. Keep evidence of consent and honor opt-outs.
- The gym automation supports membership expiry reminders. Parcel flows can send accepted/received and destination-arrival notifications. These automations send only when enabled, a contact is linked to the event, and the contact has transactional consent.
- Inbound Twilio messages containing `STOP`, `UNSUBSCRIBE`, `CANCEL`, `END`, or `QUIT` opt the matching contact out. Twilio delivery callbacks update recipient status and reconcile tenant segment reservations.
- Campaign placeholders currently support `{{name}}`, `{{first_name}}`, `{{company}}`, and `{{account_number}}`. Only `first_name` is derived from the contact name; other values come from contact attributes.
- Campaign sends are queued; the displayed segment amount is an estimate based on GSM-7 / UCS-2 encoding. Credits are captured when Twilio accepts the request. Delivery failures after acceptance do not automatically refund the segment because Twilio may bill submitted messages.

## Operational limits

- Campaign creation is immediate. Scheduled sends, cancellation, automatic retry, paid credit purchases, variable per-country pricing, platform contact CSV import, and Twilio usage reconciliation are not implemented.
- A timeout or worker failure after a possible Twilio submission marks the recipient and campaign for review and keeps the wallet reservation. Reconcile the Message SID and delivery status in Twilio before any manual adjustment; do not blindly resubmit.
- A provisioned account can exist without a configured sender. Resolve sender setup in Twilio Console and save its SID in BlePOS before approving business use.
- Protect the platform SMS console with platform roles and MFA. Never put Twilio secrets in `.env` files, source control, logs, or support tickets.

## Verification

Run the targeted suite with:

```sh
php artisan test --compact tests/Feature/SmsModuleTest.php tests/Unit/SmsSegmentCalculatorTest.php
```

These tests mock Twilio HTTP calls and validate account scoping, subaccount provisioning, signed callback handling, wallet idempotency, consent/scope enforcement, and segment calculation. A successful test run does not verify live credentials, sender registration, public callback reachability, or actual carrier delivery.
