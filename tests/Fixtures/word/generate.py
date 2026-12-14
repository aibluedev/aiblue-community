from pathlib import Path
import tempfile
from word_convert import office_session, prop
with tempfile.TemporaryDirectory() as directory:
 with office_session(Path(directory)) as desktop:
  d=desktop.loadComponentFromURL('private:factory/swriter','_blank',0,(prop('Hidden',True),))
  d.Text.String='Início: ação, informação e evidência. BEGIN127.\nMiddle239. English findings.'
  cursor=d.Text.createTextCursor();cursor.gotoEnd(False)
  table=d.createInstance('com.sun.star.text.TextTable');table.initialize(2,2);d.Text.insertTextContent(cursor,table,False)
  for cell,text in [('A1','Campo'),('B1','Valor'),('A2','Final'),('B2','731')]:table.getCellByName(cell).String=text
  cursor.gotoEnd(False);d.Text.insertString(cursor,'\nEND731. Conclusão sintética, sem autorização externa.',False)
  for ext,filter in [('doc','MS Word 97'),('docx','Office Open XML Text')]:d.storeToURL(Path('/fixtures/synthetic-word.'+ext).as_uri(),(prop('FilterName',filter),))
  d.close(True)
