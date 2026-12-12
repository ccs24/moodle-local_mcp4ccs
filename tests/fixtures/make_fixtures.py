# Generates the extraction fixtures in this directory: python3 make_fixtures.py .
import zipfile, sys, os
out = sys.argv[1]

def pdf(path, pages):
    objs = []
    kids = []
    n_pages = len(pages)
    # 1 catalog, 2 pages, 3 font, then per page: page obj, content obj
    objs.append(b"<< /Type /Catalog /Pages 2 0 R >>")
    kid_ids = [4 + 2*i for i in range(n_pages)]
    objs.append(("<< /Type /Pages /Kids [%s] /Count %d >>" % (" ".join("%d 0 R" % k for k in kid_ids), n_pages)).encode())
    objs.append(b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>")
    for i, text in enumerate(pages):
        if text is None:
            stream = b"0 0 1 rg 100 100 200 200 re f"
        else:
            stream = ("BT /F1 18 Tf 72 720 Td (%s) Tj ET" % text).encode()
        objs.append(("<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R >> >> /Contents %d 0 R >>" % (5 + 2*i)).encode())
        objs.append(b"<< /Length %d >>\nstream\n" % len(stream) + stream + b"\nendstream")
    data = b"%PDF-1.4\n"
    offsets = []
    for i, o in enumerate(objs):
        offsets.append(len(data))
        data += b"%d 0 obj\n" % (i+1) + o + b"\nendobj\n"
    xref = len(data)
    data += b"xref\n0 %d\n0000000000 65535 f \n" % (len(objs)+1)
    for off in offsets:
        data += b"%010d 00000 n \n" % off
    data += b"trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n" % (len(objs)+1, xref)
    open(path, "wb").write(data)

pdf(os.path.join(out, "sample.pdf"), ["First page about Solution Development Prompter", "Second page about Champion"])
pdf(os.path.join(out, "scan.pdf"), [None])

CT = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
W = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
with zipfile.ZipFile(os.path.join(out, "sample.docx"), "w") as z:
    z.writestr("[Content_Types].xml", CT + '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>')
    z.writestr("word/document.xml", CT + '<w:document %s><w:body>'
        '<w:p><w:r><w:t>Zażółć gęślą jaźń</w:t></w:r></w:p>'
        '<w:p><w:r><w:t xml:space="preserve">Krok </w:t></w:r><w:r><w:t>1</w:t></w:r><w:r><w:tab/><w:t>Diagnoza</w:t></w:r></w:p>'
        '<w:p/>'
        '<w:tbl><w:tr><w:tc><w:p><w:r><w:t>Komórka A</w:t></w:r></w:p></w:tc></w:tr></w:tbl>'
        '</w:body></w:document>' % W)
    z.writestr("docProps/app.xml", CT + '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Pages>2</Pages></Properties>')

P = 'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
REL = 'http://schemas.openxmlformats.org/package/2006/relationships'
RT = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/'
def slide(texts):
    sps = "".join('<p:sp><p:txBody>%s</p:txBody></p:sp>' % "".join('<a:p><a:r><a:t>%s</a:t></a:r></a:p>' % t for t in ts) for ts in texts)
    return CT + '<p:sld %s><p:cSld><p:spTree>%s</p:spTree></p:cSld></p:sld>' % (P, sps)
with zipfile.ZipFile(os.path.join(out, "sample.pptx"), "w") as z:
    z.writestr("[Content_Types].xml", CT + '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>')
    # Presentation order: slide2.xml first, then slide1.xml.
    z.writestr("ppt/presentation.xml", CT + '<p:presentation %s><p:sldIdLst><p:sldId id="256" r:id="rId2"/><p:sldId id="257" r:id="rId1"/></p:sldIdLst></p:presentation>' % P)
    z.writestr("ppt/_rels/presentation.xml.rels", CT + '<Relationships xmlns="%s"><Relationship Id="rId1" Type="%sslide" Target="slides/slide1.xml"/><Relationship Id="rId2" Type="%sslide" Target="slides/slide2.xml"/></Relationships>' % (REL, RT, RT))
    z.writestr("ppt/slides/slide2.xml", slide([["Agenda szkolenia"], ["Punkt pierwszy", "Punkt drugi"]]))
    z.writestr("ppt/slides/slide1.xml", slide([["Podsumowanie"]]))
    z.writestr("ppt/slides/_rels/slide2.xml.rels", CT + '<Relationships xmlns="%s"><Relationship Id="rId9" Type="%snotesSlide" Target="../notesSlides/notesSlide1.xml"/></Relationships>' % (REL, RT))
    z.writestr("ppt/notesSlides/notesSlide1.xml", CT + '<p:notes %s><p:cSld><p:spTree>'
        '<p:sp><p:nvSpPr><p:nvPr><p:ph type="sldImg"/></p:nvPr></p:nvSpPr></p:sp>'
        '<p:sp><p:txBody><a:p><a:r><a:t>Notatka prowadzącego</a:t></a:r></a:p></p:txBody></p:sp>'
        '<p:sp><p:nvSpPr><p:nvPr><p:ph type="sldNum"/></p:nvPr></p:nvSpPr><p:txBody><a:p><a:r><a:t>1</a:t></a:r></a:p></p:txBody></p:sp>'
        '</p:spTree></p:cSld></p:notes>' % P)

S = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
with zipfile.ZipFile(os.path.join(out, "sample.xlsx"), "w") as z:
    z.writestr("[Content_Types].xml", CT + '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>')
    z.writestr("xl/workbook.xml", CT + '<workbook %s><sheets><sheet name="Lejek" sheetId="1" r:id="rId1"/></sheets></workbook>' % S)
    z.writestr("xl/_rels/workbook.xml.rels", CT + '<Relationships xmlns="%s"><Relationship Id="rId1" Type="%sworksheet" Target="worksheets/sheet1.xml"/></Relationships>' % (REL, RT))
    z.writestr("xl/sharedStrings.xml", CT + '<sst %s><si><t>Etap</t></si><si><t>Wartość</t></si><si><t>Kwalifikacja</t></si></sst>' % S)
    z.writestr("xl/worksheets/sheet1.xml", CT + '<worksheet %s><sheetData>'
        '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row>'
        '<row r="2"><c r="A2" t="s"><v>2</v></c><c r="B2"><v>1500</v></c><c r="C2" t="inlineStr"><is><t>uwaga</t></is></c></row>'
        '</sheetData></worksheet>' % S)

O = ('xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" '
     'xmlns:draw="urn:oasis:names:tc:opendocument:xmlns:drawing:1.0" xmlns:presentation="urn:oasis:names:tc:opendocument:xmlns:presentation:1.0"')
with zipfile.ZipFile(os.path.join(out, "sample.odt"), "w") as z:
    z.writestr("mimetype", "application/vnd.oasis.opendocument.text", compress_type=zipfile.ZIP_STORED)
    z.writestr("content.xml", CT + '<office:document-content %s><office:body><office:text>'
        '<text:h>Nagłówek</text:h><text:p>Pierwszy<text:s text:c="2"/>akapit<text:tab/>z tabulatorem</text:p>'
        '<text:p>Druga<text:line-break/>linia</text:p></office:text></office:body></office:document-content>' % O)
with zipfile.ZipFile(os.path.join(out, "sample.odp"), "w") as z:
    z.writestr("mimetype", "application/vnd.oasis.opendocument.presentation", compress_type=zipfile.ZIP_STORED)
    z.writestr("content.xml", CT + '<office:document-content %s><office:body><office:presentation>'
        '<draw:page draw:name="1"><draw:frame><draw:text-box><text:p>Slajd pierwszy</text:p></draw:text-box></draw:frame>'
        '<presentation:notes><draw:frame><draw:text-box><text:p>Notatka ODP</text:p></draw:text-box></draw:frame></presentation:notes></draw:page>'
        '<draw:page draw:name="2"><draw:frame><draw:text-box><text:p>Slajd drugi</text:p></draw:text-box></draw:frame></draw:page>'
        '</office:presentation></office:body></office:document-content>' % O)

# H5P packages (h5p.json + content/content.json only; libraries are not needed for text extraction).
import json
def h5p(name, title, library, content):
    with zipfile.ZipFile(os.path.join(out, name), "w") as z:
        z.writestr("h5p.json", json.dumps({"title": title, "mainLibrary": library, "language": "pl",
            "embedTypes": ["iframe"], "preloadedDependencies": [{"machineName": library, "majorVersion": 1, "minorVersion": 0}]}))
        z.writestr("content/content.json", json.dumps(content, ensure_ascii=False))

multichoice = {
    "question": "<p>Kto jest Championem?</p>",
    "answers": [
        {"text": "<div>Osoba z wpływem, która chce zmiany</div>", "correct": True,
         "tipsAndFeedback": {"tip": "", "chosenFeedback": "<div>Dobrze, to Champion</div>", "notChosenFeedback": ""}},
        {"text": "<div>Każdy uprzejmy rozmówca</div>", "correct": False,
         "tipsAndFeedback": {"tip": "", "chosenFeedback": "<div>Nie, uprzejmość to za mało</div>", "notChosenFeedback": ""}},
    ],
    "overallFeedback": [{"from": 0, "to": 100, "feedback": "Wynik"}],
    "behaviour": {"enableRetry": True, "singlePoint": False},
    "UI": {"checkAnswerButton": "Sprawdź", "showSolutionButton": "Pokaż rozwiązanie"},
}
blanks = {
    "text": "<p>Uzupełnij luki.</p>",
    "questions": ["<p>Rozmowę prowadzimy według *SDP*.</p>", "<p>Wartość mierzymy w *złotych/PLN:waluta*.</p>"],
    "behaviour": {"caseSensitive": False},
    "overallFeedback": [{"from": 0, "to": 100}],
}
h5p("h5p_multichoice.h5p", "Champion", "H5P.MultiChoice", multichoice)
h5p("h5p_blanks.h5p", "Luki", "H5P.Blanks", blanks)
h5p("h5p_questionset.h5p", "Quiz CCS", "H5P.QuestionSet", {
    "introPage": {"showIntroPage": True, "title": "Quiz CCS", "introduction": "<p>Sprawdź wiedzę o procesie.</p>"},
    "questions": [
        {"library": "H5P.MultiChoice 1.16", "params": multichoice, "subContentId": "a1"},
        {"library": "H5P.Blanks 1.14", "params": blanks, "subContentId": "a2"},
        {"library": "H5P.TrueFalse 1.8", "params": {"question": "<p>Lejek to prognoza.</p>", "correct": "false",
            "l10n": {"trueText": "Prawda", "falseText": "Fałsz"}}, "subContentId": "a3"},
    ],
    "texts": {"prevButton": "Wstecz", "nextButton": "Dalej"},
    "endGame": {"showResultPage": True, "solutionButtonText": "Pokaż rozwiązanie"},
})
