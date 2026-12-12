=== CoDi Checkout for WooCommerce ===
Contributors: alexregueyra
Tags: codi, payments, mexico, qr, split payments
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.6.3
License: MIT
License URI: https://opensource.org/licenses/MIT

Accept CoDi payments (Banco de México) in WooCommerce with no card fees: QR codes, push requests to the customer's phone and split bills.

== Description ==

CoDi is Banco de México's instant payment system: the customer pays from their bank app, the money arrives in seconds and there are no card fees. This plugin adds "Pay with CoDi" to the WooCommerce checkout.

* **QR payments:** after checkout the customer scans a QR code with their bank app. The page updates by itself and the order is confirmed in seconds, even if the customer closed the page.
* **Split the bill:** the order can be split between 2 and 10 people. Each person pays their share with their own QR code, or receives the payment request directly in their bank app by entering their phone number.
* **Expired codes:** the customer can generate new codes; in a split bill only the people who have not paid get a new one.
* **Overpayments:** if someone pays a code that was replaced, the order shows how much to refund and to which account.
* **Digital products:** WooCommerce delivers downloads by email as soon as the payment is confirmed.
* **Order screen:** every order shows the charge live: who paid, how much and the transaction IDs.
* Spanish (Mexico and Spain) and English.

= How it works =

The plugin talks to a small backend that you deploy in your own AWS account (AWS CDK, Lambda in Python, API Gateway and DynamoDB). The backend creates the charges with the payment provider ([Pey](https://pey.mx)), verifies the signature of every webhook and never counts a payment twice. The provider is swappable without changing the plugin.

Source code, backend and installation guide: https://github.com/AlexRegueyra/codi-checkout

= External services =

This plugin sends data to **your own backend** (the URL you set in the settings), which in turn uses the Pey API to create CoDi charges.

* What is sent, and when: when a customer chooses CoDi at checkout, the order number and total; when they split the bill, the number of people and the phone numbers they enter (only to send the payment request); the payment page then asks for the charge status every few seconds.
* The backend sends the charge to Pey (https://pey.mx). Pey's terms and privacy policy apply: https://pey.mx
* What your backend keeps: the charge, its amount, the last 4 digits of the phones used to split and, when money must be returned, the payer's CLABE. It is deleted automatically after 90 days. The notes on the order stay in your store.

No data is sent until the store owner sets the backend URL and the customer chooses CoDi.

== Installation ==

1. Deploy the backend (see the README in the repository) and copy its `ApiUrl` and store key.
2. Upload the plugin through Plugins → Add New → Upload Plugin, and activate it. WooCommerce is required and the store currency must be MXN.
3. Go to WooCommerce → Settings → Payments → CoDi (Pey), paste the backend URL and the store key, save, and click "Test connection".

== Frequently Asked Questions ==

= Does the customer need an app? =

No extra app: any Mexican bank app with CoDi (Banamex, BBVA, Banorte, BanCoppel, and others) can scan the QR or accept the payment request.

= What happens if the customer closes the page before paying? =

The payment is confirmed by webhook and by a periodic check, so the order is updated anyway. If they come back, the store shows a bar to return to the pending payment.

= Can a payment be refunded from WooCommerce? =

CoDi has no automatic refunds through the provider. When money must be returned, the order shows the amount and the payer's account so the store can send a transfer.

== Changelog ==

= 0.6.3 =
* An order is only completed if the CoDi payment covers its current total. If the store changed the total after the QR was created, the order goes on hold with a note.
* Changing the backend URL forgets the store key, so the key can't be sent to another server.
* Friends with the shared payment link can no longer cancel the order.
* Deleting the plugin removes its settings and the store key.
* Backend (redeploy it to get these): a payment notification is never lost if the database fails, simultaneous payments are all counted, and charges are deleted after 90 days.

= 0.6.2 =
* Privacy: friends who open a shared payment link only see the payment, never the buyer's name, email, phone, address or notes.
* Security: the store key is kept apart from the gateway settings and is never sent back to the browser or returned by the REST API. After updating, replace the key if other people have shop manager access.
* The "pending payment" bar no longer writes the order link in the page, so a page cache can't show it to someone else.
* Customers see a generic message on connection errors; the details go to the WooCommerce log.

= 0.6.1 =
* Anti-abuse: a bill can be split at most 3 times, and each phone number gets at most 3 payment requests per hour (then that person pays with a QR). Phone numbers are never stored in clear.
* Clear message when the split limit is reached.

= 0.6.0 =
* Passes the official Plugin Check: escaped output, translator comments, sanitized input.
* readme.txt in WordPress.org format.

= 0.5.3 =
* The payment page no longer asks guests to confirm their email.

= 0.5.0 =
* Split bills can be redone while nobody has paid; overpayments are flagged for refund with the payer's account.
* After codes expire, only the people who have not paid get new ones.
