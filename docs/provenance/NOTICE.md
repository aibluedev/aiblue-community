# Third-party source notices

Application bootstrap: official laravel/react-starter-kit,
https://github.com/laravel/react-starter-kit
revision dbd4817d2d2936be14bc1ca7c94692fcef20b6b1.
Downloaded archive SHA-256:
ca4663428c0e53807055930537e1063c2cfd507a8e6924bf7898bf2281b332a0.
The upstream composer manifest declares MIT. Its original manifest is retained
alongside this notice. The project license declaration applies to original
platform code only; it does not replace third-party licenses.

MIT License — upstream Laravel starter portions
Copyright (c) Taylor Otwell and Laravel contributors.

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in
all copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
THE SOFTWARE.

Installed Composer/npm distributions retain their license files in vendor/
and node_modules/. Release packaging must preserve these files. Lockfiles
record package versions, official distribution origins and integrity metadata.
No proprietary reference archive or commercial application source was used.

License review selections:

- nette/schema and nette/utils explicitly offer New BSD OR GPL in their bundled
  license.md. This application selects BSD-3-Clause and retains their notices.
- type-fest offers MIT OR CC0; this application selects MIT.
- caniuse-lite build data: CC-BY-4.0; preserve its LICENSE and upstream attribution
  to the caniuse database contributors when distributing build tooling.
- lightningcss build tooling: MPL-2.0, unmodified. Preserve its license and source
  location from the lockfile; do not include compiler binaries in runtime images.
- Other accepted SPDX identifiers are checked by scripts/inventory.php. Newly
  introduced license identifiers fail that gate until reviewed.

Bundled typeface: Inter Tight Variable, @fontsource-variable/inter-tight 5.3.0,
SIL OFL-1.1. Copyright 2022 The Inter Project Authors
(https://github.com/rsms/inter-tight).
The unmodified Latin and Latin Extended upright font files and full license are
also retained under resources/fonts/ for reuse with the plain CSS font definitions.
The npm distribution and generated third-party notices preserve the license.
Font assets are included in the application build; neither browser visits nor
builds fetch fonts from an external font service.

## Structural PDF admission dependency — 2026-11-05

The isolated PDF processor installs unmodified pypdf 6.21.4 from official PyPI,
BSD-3-Clause, with the wheel SHA256 pinned in docker/parser/requirements.txt.
The distribution retains its complete license under /opt/pdf-security/ in the
image. Source: https://github.com/py-pdf/pypdf ; API contract:
https://pypdf.readthedocs.io/en/stable/modules/PdfReader.html .
No optional provider, cryptographic or network extras are installed.

## Connector provider trademarks — 2026-11-06

The connector UI uses unchanged official Google Drive, GitHub, Notion and Slack
artwork, locally bundled under the providers' retained trademark/copyright and
usage terms, not aiBlue's Apache-2.0 license. Exact official resource URLs, file
hashes and acquisition limits are in `connector-brand-assets.json`; attribution
and public guideline links are served at `public/brand/connectors/NOTICE.txt`.
Existing GitHub identity files are reused and reverified against the current
official archive. No brand paths/colors are modified or recreated. Planned
service labels remain Coming soon; no partnership or endorsement is asserted.
