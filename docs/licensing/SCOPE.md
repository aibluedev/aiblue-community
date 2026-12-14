# Community license scope — owner decision, 5 November 2026

Rights holder: Wilson de Carvalho Monteiro. Initial year: 2026. Product name:
aiBlue Community (not a separate legal entity). The owner explicitly approved
Apache-2.0 for original Community application code and original public integration
contracts. LICENSE contains the unchanged official Apache-2.0 text; NOTICE records
attribution. This decision does not authorize publication, signing or deployment.

## Covered original work

Original work in `app/`, `bootstrap/`, `config/`, `contracts/`, `database/`,
`lang/`, `resources/`, `routes/`, `tests/`, `scripts/`, `docker/`, `examples/`,
and original application code in `public/`, plus original root application/build
configuration and `artisan`, is covered. Original public integration contracts
are included; this does not open a third-party SDK or marketplace program.
The grant applies only to original work, not everything located under a covered
path. Original accompanying product documentation is covered except private
inputs, confidential evidence and separately identified third-party material.
Generated assets carry the licenses of their constituent source, not blanket
ownership under the aiBlue copyright line.

## Exclusions and retained obligations

- Proprietary Core cognitive packages/source/authorization proofs and separately
  licensed commercial extensions are excluded, even if installed alongside the
  base. Community distribution must not include them.
- Laravel starter portions retain MIT and their original copyright; see
  `docs/provenance/NOTICE.md` and `starter-composer.json`. Dependencies under
  `vendor/`, `node_modules/`, processor operating-system packages, fonts, icons,
  identity-provider logos, generated third-party bundles and license texts retain
  upstream terms. See dependency/checksum inventories and bundled notices.
- Private credentials, user uploads, database records, screenshots and confidential
  evaluation evidence are not granted as Community distribution inputs. The curated
  source/package allowlists exclude private deployment evidence.
- aiBlue trademarks and hosted services are separate; this does not restrict the
  Apache rights in the covered original code.

Unresolved ownership or incompatible terms must block inclusion of the affected
component until reviewed, not be replaced by the owner's attribution. Existing
inventories and automated checks are technical evidence, not a blanket legal
clearance of every historical artifact or all transitive operating-system terms.
No new unresolved component was established by this metadata/packaging change;
exact release notice/license inventory remains a required distribution gate.

## Distribution contract

Source and curated installer include LICENSE, NOTICE, this scope, upstream source
notices and the generated third-party-notices file. Runtime and web images retain
LICENSE/NOTICE and scope/upstream notices outside the public web root; the public
third-party notice remains served with assets. Processor images retain their own
upstream licenses and unchanged package notices; they are not relicensed.
Manifest license fields describe original base code only. npm remains private.
Installation needs no central activation; optional catalog credentials are not
an open-source license or authority to issue Core/commercial licenses.
