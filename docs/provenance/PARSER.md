# Isolated document parser dependency record

The parser is original Python standard-library orchestration plus official Alpine
Poppler utilities, separate from the PHP application. Inspected 2026-10-24:
Python 3.13.17, Poppler/poppler-utils 25.12.0-r1, linux/arm64 local build. The pinned
base digest and exact utility package constraint are in docker/parser/Dockerfile.
Actual image ID, executable SHA-256 and all installed APK package/license metadata
are in parser-image.txt, parser-tools-sha256.txt and parser-apk-installed.txt.
These describe the local built image, not a signed or published distribution.

Origin: https://poppler.freedesktop.org/ and the official Alpine package repository
https://pkgs.alpinelinux.org/package/v3.24/main/aarch64/poppler-utils . Alpine and
installed package metadata identify GPL-2.0-or-later. pdftotext reports:
Copyright 2005-2025 The Poppler Developers; Copyright 1996-2011, 2022 Glyph & Cog,
LLC. Preserve these notices and the applicable licenses/source materials in any
later parser distribution. No customer distribution/source-offer compliance is
claimed from this local development build. The separate GPL utility is not copied
into the PHP codebase. Transitive packages still resolve from mutable Alpine
repositories; bit-for-bit reproducibility is not established.

No Composer/npm package was added for AI execution. The thin adapter uses the
existing licensed Laravel HTTP/Guzzle stack. The existing dependency inventories,
Inter Tight OFL assets and signing preparation remain intact. No commercial
reference source or official proprietary aiBlue Core package was an input.

## OCR addition — 2026-10-26

Original bounded orchestration now uses official Alpine Tesseract5.5.2-r0,
por/eng data5.5.2-r0 (Apache-2.0), Pillow12.2.0-r0 (HPND), and Alpine
Python3.14.8. Direct OCR packages are pinned in Dockerfile. `ocr-image.txt`,
`ocr-tools-sha256.txt`, `ocr-apk-installed.txt` record the built image, executable/
trained-data hashes and installed metadata. These supplement, rather than replace,
the historical parser records. Poppler25.12.0-r1 remains GPL-2.0-or-later.
Tesseract source: https://github.com/tesseract-ocr/tesseract ; data:
https://github.com/tesseract-ocr/tessdata ; Pillow:
https://github.com/python-pillow/Pillow . Preserve upstream notices and applicable
source-distribution obligations before distribution. The image is local only;
no signed provenance or bit-for-bit reproducibility is claimed. Signed=false.

## Local structural-admission correction — 2026-11-05

The PDF processor uses pypdf 6.21.4 (BSD-3-Clause, official wheel pinned by
SHA256 in `docker/parser/requirements.txt`) solely for structural inspection.
A subprocess with existing CPU/address-space/output/time limits walks resolved
trailer objects, including referenced compressed objects and decoded PDF names.
It does not execute actions or scan arbitrary compressed bytes as name tokens.
Actions/scripts/embedded-file names, encryption, unverifiable structures and
explicit traversal/decompression bounds fail closed. Ordinary PDF content
strings containing `/JS` are not executable PDF name objects.
The original PDF is not rewritten. Poppler/OCR extraction and coverage controls
remain separate. The dependency's full BSD license stays inside the image.
This is not malware certification or a proof of full visual/document analysis.
The fix is local/Community-test only until a new signed AMD64 pilot release.
