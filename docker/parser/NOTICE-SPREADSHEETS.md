# Spreadsheet reader origins and notices

The existing isolated parser uses the following official licensed, hash-locked pure-Python wheels. No runtime package installation or dynamic dependency discovery is supported.

| Package    | Version | License                    | Official source                      |
| ---------- | ------- | -------------------------- | ------------------------------------ |
| openpyxl   | 3.1.5   | MIT/Expat                  | https://openpyxl.readthedocs.io/     |
| xlrd       | 2.0.2   | BSD                        | https://xlrd.readthedocs.io/         |
| defusedxml | 0.7.1   | Python Software Foundation | https://pypi.org/project/defusedxml/ |
| et-xmlfile | 2.0.0   | MIT                        | https://pypi.org/project/et-xmlfile/ |

`requirements.txt` pins official wheel SHA256 digests and all nonoptional transitive dependencies. The existing image's locked pip install retains package metadata/license files in `/opt/pdf-security/*.dist-info`; retain those copyright and complete license notices in any future authorized distribution and SBOM. Do not strip them or substitute copied implementations. The previously accepted pypdf6.21.4 pin/hash and PDF security helper remain unchanged.

No dependency was installed or image built in this source-only increment. Actual dependency/license inclusion and target Python3.13/Alpine execution remain checks for an authorized dependency stage; source metadata alone is not image acceptance.
