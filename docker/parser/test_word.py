"""SIMULATED original Word fixtures; actual isolated parser/converter, no provider calls."""
import hashlib
import io
import os
from pathlib import Path
import subprocess
import tempfile
import time
import unittest
import zipfile
import xml.etree.ElementTree as ET
import word


def fixture(body=None, extra=None):
    body = body or '''<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Início — ação e informação</w:t></w:r></w:p>
    <w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr></w:pPr><w:r><w:t>List item: autorização 127</w:t></w:r></w:p>
    <w:tbl><w:tr><w:tc><w:p><w:r><w:t>Nome</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>Valor</w:t></w:r></w:p></w:tc></w:tr><w:tr><w:tc><w:p><w:r><w:t>Final</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>731</w:t></w:r></w:p></w:tc></w:tr></w:tbl>
    <w:p><w:r><w:t>English conclusion: cobalt 417.</w:t><w:footnoteReference w:id="1"/></w:r></w:p>'''
    package = {
        '[Content_Types].xml': '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
        '_rels/.rels': '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
        'word/document.xml': '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'+body+'</w:body></w:document>',
    }
    package.update(extra or {})
    out=io.BytesIO()
    with zipfile.ZipFile(out,'w',zipfile.ZIP_DEFLATED) as z:
        for name, text in package.items():
            z.writestr(name,text)
    return out.getvalue()


class WordParserTest(unittest.TestCase):
    def parse(self, raw=None, limit=5000000):
        return word.docx(raw or fixture(),limit,time.monotonic()+30)

    def text(self,result):
        return ''.join(p['text'] for p in result['pages'])

    def test_docx_structure_portuguese_english_and_logical_references(self):
        result=self.parse();text=self.text(result)
        self.assertEqual('ready',result['status']);self.assertFalse(result['verified_page_mapping'])
        self.assertEqual('word_text_segment',result['page_unit'])
        for expected in ['[body:p1] # Início — ação e informação','- List item: autorização 127','[body:table1:r2:c2:p1] 731','English conclusion: cobalt 417.']:
            self.assertIn(expected,text)
        self.assertNotIn('[page ',text)

    def test_header_footer_notes_comments_and_revisions_are_qualified(self):
        def part(root,inner):return f'<w:{root} xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">{inner}</w:{root}>'
        para='<w:p><w:r><w:t>Nota atribuída 229</w:t></w:r></w:p>'
        result=self.parse(fixture('<w:p><w:r><w:t>Visible</w:t></w:r><w:ins><w:r><w:t> INSERTED</w:t></w:r></w:ins><w:del><w:r><w:delText>DELETED</w:delText></w:r></w:del><w:r><w:rPr><w:vanish/></w:rPr><w:t>HIDDEN</w:t></w:r><w:r><w:instrText>DDE dangerous-command</w:instrText><w:t> Stored field</w:t></w:r></w:p>',{
            'word/header1.xml':part('hdr',para),'word/footer1.xml':part('ftr',para),
            'word/footnotes.xml':part('footnotes','<w:footnote w:id="1">'+para+'</w:footnote>'),
            'word/endnotes.xml':part('endnotes','<w:endnote w:id="1">'+para+'</w:endnote>'),
            'word/comments.xml':part('comments','<w:comment w:id="2">'+para+'</w:comment>'),
        }))
        text=self.text(result)
        for label in ['header1:p1','footer1:p1','footnotes:1:p1','endnotes:1:p1','comments:2:p1','INSERTED','Stored field']:
            self.assertIn(label,text)
        for excluded in ['DELETED','HIDDEN','dangerous-command']:
            self.assertNotIn(excluded,text)
        for key in ['tracked_insertions','tracked_deletions','hidden_runs','comments','fields']:
            self.assertEqual(1,result['word_structure'][key])

    def test_inherited_hidden_styles_and_explicit_visibility_override_are_respected(self):
        styles='<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:style w:type="character" w:styleId="Hidden"><w:rPr><w:vanish/></w:rPr></w:style><w:style w:type="character" w:styleId="Child"><w:basedOn w:val="Hidden"/></w:style></w:styles>'
        body='<w:p><w:r><w:rPr><w:rStyle w:val="Child"/></w:rPr><w:t>PRIVATE HIDDEN</w:t></w:r><w:r><w:rPr><w:rStyle w:val="Hidden"/><w:vanish w:val="false"/></w:rPr><w:t>Visible override</w:t></w:r></w:p>'
        result=self.parse(fixture(body,{'word/styles.xml':styles}))
        self.assertNotIn('PRIVATE HIDDEN',self.text(result));self.assertIn('Visible override',self.text(result))
        self.assertEqual(1,result['word_structure']['hidden_runs'])

    def test_images_and_embedded_content_are_partial_not_claimed_analyzed(self):
        for tag in ['drawing','object','altChunk']:
            result=self.parse(fixture('<w:p><w:r><w:'+tag+'/></w:r></w:p>'))
            self.assertEqual('partial',result['status']);self.assertEqual('word_content_not_fully_extractable',result['reason'])

    def test_mislabeled_encrypted_active_external_and_traversal_packages_fail_closed(self):
        inputs=[b'not a Word document',fixture(extra={'../escape':'bad'}),fixture(extra={'word/vbaProject.bin':b'blocked'}),fixture(extra={'word/_rels/document.xml.rels':'<Relationships><Relationship TargetMode="External" Type="image" Target="file:///private"/></Relationships>'}),fixture(extra={'word/document.xml':'<!DOCTYPE x [<!ENTITY a "secret">]><x>&a;</x>'}),fixture(extra={'word/document.xml':('<!DOCTYPE x [<!ENTITY a "secret">]><x>&a;</x>').encode('utf-16')})]
        for raw in inputs:
            with self.assertRaises((ValueError, ET.ParseError)):
                self.parse(raw)

    def test_hyperlink_anchor_is_text_only_and_never_followed(self):
        raw=fixture('<w:p><w:hyperlink><w:r><w:t>Visible anchor</w:t></w:r></w:hyperlink></w:p>',{'word/_rels/document.xml.rels':'<Relationships><Relationship TargetMode="External" Type="https://example.test/hyperlink" Target="https://does-not-resolve.invalid/"/></Relationships>'})
        result=self.parse(raw);self.assertIn('Visible anchor',self.text(result));self.assertEqual(1,result['word_structure']['external_hyperlinks_not_followed'])

    def test_extracted_limit_is_explicit_and_tail_is_never_truncated(self):
        raw=fixture('<w:p><w:r><w:t>'+('á' * 75000)+' END731</w:t></w:r></w:p>')
        result=self.parse(raw);self.assertIn('END731',result['pages'][-1]['text']);self.assertGreater(result['page_count'],1)
        with self.assertRaisesRegex(ValueError,'extracted_character_limit'):
            self.parse(raw,1000)
        with self.assertRaisesRegex(ValueError,'word_processing_timeout'):
            word.docx(raw,5000000,time.monotonic()-1)

    def test_zip_node_and_part_limits_are_bounded(self):
        with self.assertRaisesRegex(ValueError,'word_resource_limit'):
            self.parse(fixture(extra={f'word/unused{i}.xml':'<x/>' for i in range(2050)}))
        with self.assertRaisesRegex(ValueError,'word_resource_limit'):
            self.parse(fixture('<w:p>'+('<w:r>'*70)+'x'+('</w:r>'*70)+'</w:p>'))

    @unittest.skipUnless(os.environ.get('REQUIRE_WORD_CONVERSION') == 'true','actual LibreOffice required; not a DOC proof on this host')
    def test_genuine_binary_doc_conversion_and_encryption_rejection(self):
        import olefile
        with tempfile.TemporaryDirectory() as directory:
            from word_convert import office_session, prop
            root=Path(directory);path=root/'fixture.doc'
            # Genuine Writer-generated CFB document; never a renamed ZIP or text file.
            with office_session(root) as desktop:
                doc=desktop.loadComponentFromURL('private:factory/swriter','_blank',0,(prop('Hidden',True),))
                doc.Text.String='Início — ação e informação\nEnglish conclusion: cobalt 417. Final 731.'
                doc.storeToURL(path.as_uri(),(prop('FilterName','MS Word 97'),))
                doc.close(True)
            self.assertTrue(path.is_file())
            raw=path.read_bytes();self.assertTrue(raw.startswith(b'\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1'))
            converted=word.legacy(raw,5000000,time.monotonic()+80)
            self.assertEqual('ready',converted['status']);self.assertIn('731',self.text(converted));self.assertIn('informação',self.text(converted))
            installed=subprocess.check_output(['dpkg-query','-W','-f=${Version}','libreoffice-writer-nogui'],text=True).strip()
            self.assertEqual(installed,converted['conversion']['engine_package_version'])
            self.assertEqual(hashlib.sha256(raw).hexdigest(),converted['conversion']['source_sha256']);self.assertFalse(converted['conversion']['temporary_representation_retained'])
            with olefile.OleFileIO(str(path),write_mode=True) as ole:
                original=bytearray(ole.openstream('WordDocument').read());original[11] |= 1;ole.write_stream('WordDocument',bytes(original))
            with self.assertRaisesRegex(ValueError,'word_encrypted_not_supported'):
                word.legacy(path.read_bytes(),5000000,time.monotonic()+80)


if __name__=='__main__':
    unittest.main()
