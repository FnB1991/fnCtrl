# Third-party components

fnControl is custom PHP written for this project. The application itself uses no Composer packages at runtime
(the `require-dev` PHPStan dependency is only for development checks). Bundled third-party components:

| Component | Version | Location | License | License file |
|---|---|---|---|---|
| FPDF | 1.9 | `app/Lib/FPDF/` | FPDF license (permissive, free use, copy, modify, distribute) | `app/Lib/FPDF/license.txt` |
| PHP QR Code | 1.1.4 | `app/Lib/QR/` | GNU LGPL 3.0 or later | `app/Lib/QR/LICENSE` |
| jsQR (cozmo/jsQR) | 1.4.0 (identical to the npm `dist/jsQR.js`) | `public/assets/vendor/jsQR.js` | Apache License 2.0 | `public/assets/vendor/jsQR.LICENSE` |
| Inter typeface | — | `public/assets/fonts/` | SIL Open Font License 1.1 | `public/assets/fonts/OFL.txt` |

Notes:
- `third_party.json` lists every bundled file with its SHA-256; `php bin/fncontrol-third-party.php` checks them (CI runs it)
  and prints the OSV identifiers used to look up known vulnerabilities (2.3.0).
- PDF output uses the bundled `MiniPDF` class (custom) and FPDF with the PDF base fonts (Helvetica, Courier, Times).
- The upstream files of FPDF are included unchanged. PHP QR Code is included unchanged except one modification (2.9.2):
  in `app/Lib/QR/qrencode.php`, `QRrawcode::getCode()` casts the block column index to `int` explicitly (PHP 8.1+
  reported "implicit conversion from float to int"; the result is the same index as before). PHP QR Code is distributed
  as readable PHP source, so it can be replaced or modified as the LGPL requires.
- jsQR (cozmo/jsQR, Apache-2.0): the bundled file carries no license header, so the full, unmodified Apache License 2.0
  text is shipped next to it as `public/assets/vendor/jsQR.LICENSE` (v1.4.0-pl2). jsQR is included unchanged.
- `app/data/cmr_field_positions_mm.csv` holds the CMR field positions for the AVC-2002 form; it contains no data of
  any company. No customer, carrier or shipment data and no real documents are part of the code (v1.3.0-pl11).
