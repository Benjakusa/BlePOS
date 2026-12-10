# BlePOS — External Integrations Specification

## 1. Safaricom M-Pesa (Daraja API 2.0)

BlePOS supports server initiated STK Push and callback-confirmed settlement for platform invoices and tenant POS sales. Configuration, deployment requirements, failure states, and current limits are documented in [M-Pesa integration and operations](MPESA_INTEGRATION.md). The integration uses a tokenized callback at `POST /api/mpesa/callback/{token}`; it does not implement C2B Paybill/Till auto-matching or B2C payouts.

At POS checkout, a cashier can split a bill between cash and M-Pesa. Cash is included in the pending checkout, while the STK request charges only the remaining whole-shilling M-Pesa balance. The sale and inventory are finalized only after a valid M-Pesa callback confirms that balance. The cashier shift records the cash and M-Pesa portions separately.

---

## 2. KRA eTIMS (Electronic Tax Invoice Management System)

KRA eTIMS is the mandatory fiscalization system enforced by the Kenya Revenue Authority. Every commercial transaction must generate a cryptographically signed electronic tax invoice.

### 2.1 Integration Modes
1. **OSCU (Online Sales Control Unit)**: Real-time cloud-to-cloud API integration.
2. **VSCU (Virtual Sales Control Unit)**: Server-side cryptographic signing engine with batch transmission.

### 2.2 Operational Flow
- Each sale calculates VAT per item (Standard 16%, Zero Rated 0%, Exempt).
- Sale payload is structured to KRA specifications: Tenant KRA PIN, Branch Code, Buyer PIN (for B2B), Invoice Number, Line Items, HS Codes, Total Tax.
- Fiscal signing server returns: Fiscal Day, Fiscal Receipt Number, Internal Data Hash, and KRA Signature.
- A standardized KRA QR code is generated using `bacon/bacon-qr-code` and printed at the bottom of the thermal receipt.
- Offline Fallback: If KRA endpoints are unreachable, invoices are queued locally with offline fiscal sequences and synchronized automatically upon connection recovery.

---

## 3. POS Peripherals & Hardware Integration

- **ESC/POS Thermal Receipt Printers**: High-speed direct printing to 80mm and 58mm thermal printers via USB, Network (TCP/IP Port 9100), and Bluetooth.
- **Barcode & QR Scanners**: Supported: USB or Bluetooth barcode scanners in **HID/keyboard-emulation mode**, with **Enter, Tab, or CR+LF suffix**, scanning **EAN/UPC barcodes** and internal **SKU codes**. Camera scanning, proprietary modes, and serial/COM-port scanners are not supported. If a scan does not register, confirm the scanner is in keyboard mode and the POS tab is focused (scans while a modal or another text input is active are intentionally ignored).
- **Electronic Cash Drawers**: Standard 12V/24V pulse kick via the thermal printer RJ11/RJ12 drawer kick port.
- **Customer Facing Displays (CFD)**: Dual-screen support rendering live cart totals and promotional media.
