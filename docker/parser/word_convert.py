"""Private legacy-DOC conversion. No UI, macros, link updates or network listener."""
from contextlib import contextmanager
import os
from pathlib import Path
import subprocess
import sys
import time
import uuid
import uno
import unohelper
from com.sun.star.beans import PropertyValue
from com.sun.star.task import XInteractionHandler


class RejectInteraction(unohelper.Base, XInteractionHandler):
    def handle(self, request):
        for continuation in request.getContinuations():
            abort = continuation.queryInterface(uno.getTypeByName('com.sun.star.task.XInteractionAbort'))
            if abort:
                abort.select()
                return


def prop(name, value):
    item = PropertyValue()
    item.Name, item.Value = name, value
    return item


@contextmanager
def office_session(home):
    pipe='aiblue_'+uuid.uuid4().hex
    office=subprocess.Popen(['/usr/bin/libreoffice','-env:UserInstallation='+(home/'profile').as_uri(),'--headless','--invisible','--nologo','--nodefault','--norestore','--nofirststartwizard','--accept=pipe,name='+pipe+';urp;StarOffice.ComponentContext'],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    try:
        local=uno.getComponentContext()
        resolver=local.ServiceManager.createInstanceWithContext('com.sun.star.bridge.UnoUrlResolver',local)
        context=None
        for _ in range(100):
            try:
                context=resolver.resolve('uno:pipe,name='+pipe+';urp;StarOffice.ComponentContext')
                break
            except Exception:
                if office.poll() is not None:
                    raise RuntimeError('converter_unavailable')
                time.sleep(0.1)
        if context is None:
            raise RuntimeError('converter_unavailable')
        desktop=context.ServiceManager.createInstanceWithContext('com.sun.star.frame.Desktop',context)
        yield desktop
    finally:
        office.terminate()
        try:
            office.wait(timeout=3)
        except subprocess.TimeoutExpired:
            office.kill()
            office.wait()


def convert(source, target):
    with office_session(Path(os.environ['HOME'])) as desktop:
        document=desktop.loadComponentFromURL(source.as_uri(),'_blank',0,tuple(prop(k,v) for k,v in [('Hidden',True),('ReadOnly',True),('MacroExecutionMode',0),('UpdateDocMode',0),('InteractionHandler',RejectInteraction()),('FilterName','MS Word 97'),('Password','')]))
        if document is None:
            raise RuntimeError('word_conversion_failed')
        try:
            document.storeToURL(target.as_uri(),(prop('FilterName','Office Open XML Text'),prop('Overwrite',False)))
        finally:
            document.close(True)


if __name__ == '__main__':
    try:
        convert(Path(sys.argv[1]).resolve(),Path(sys.argv[2]).resolve())
    except Exception:
        # Exceptions may contain private document paths or contents. Exit code only.
        sys.exit(2)
