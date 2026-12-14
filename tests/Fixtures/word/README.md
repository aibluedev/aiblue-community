# Original SIMULATED Word fixtures

These documents contain only original synthetic PT/EN paragraphs, a two-column table and beginning/middle/end markers. `generate.py` created both formats through LibreOffice Writer 25.8.7.3 in the isolated offline parser, using its public UNO API. The legacy DOC is an actual CFB Word document, not a renamed ZIP/text file. The DOCX is a Writer-exported Office Open XML document. No private owner document, Core, provider credential or output was used.

The generator uses `/fixtures` as a test-only output and a private temporary Writer profile. Production legacy conversion separately forces no macros/no link updates and rejects interaction. Word binaries may contain generated creation metadata; the saved fixture hashes identify these exact files rather than promising byte-reproducible Writer exports.
