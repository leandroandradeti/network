import json
import re
import sys
import zipfile
import xml.etree.ElementTree as ET
from pathlib import PurePosixPath


MAIN_NS = "{http://schemas.openxmlformats.org/spreadsheetml/2006/main}"
DOC_REL_NS = "{http://schemas.openxmlformats.org/officeDocument/2006/relationships}"
PKG_REL_NS = "{http://schemas.openxmlformats.org/package/2006/relationships}"


def fail(message):
    print(message, file=sys.stderr)
    raise SystemExit(1)


def column_index(reference):
    match = re.match(r"([A-Z]+)", reference.upper())
    if not match:
        return 0
    index = 0
    for character in match.group(1):
        index = index * 26 + ord(character) - ord("A") + 1
    return index - 1


def read_workbook(path):
    with zipfile.ZipFile(path) as workbook:
        infos = workbook.infolist()
        if sum(item.file_size for item in infos) > 128 * 1024 * 1024:
            fail("O conteúdo descompactado da planilha excede 128 MB.")

        workbook_root = ET.fromstring(workbook.read("xl/workbook.xml"))
        relationships_root = ET.fromstring(workbook.read("xl/_rels/workbook.xml.rels"))
        relationships = {
            relation.attrib["Id"]: relation.attrib["Target"]
            for relation in relationships_root.findall(f"{PKG_REL_NS}Relationship")
        }
        shared_strings = []
        if "xl/sharedStrings.xml" in workbook.namelist():
            for item in ET.iterparse(workbook.open("xl/sharedStrings.xml"), events=("end",)):
                element = item[1]
                if element.tag == f"{MAIN_NS}si":
                    shared_strings.append("".join(node.text or "" for node in element.iter(f"{MAIN_NS}t")))
                    element.clear()

        sheets = []
        for sheet in workbook_root.findall(f".//{MAIN_NS}sheet"):
            relation_id = sheet.attrib.get(f"{DOC_REL_NS}id")
            target = relationships.get(relation_id)
            if not target:
                continue
            member = str(PurePosixPath("xl") / target.lstrip("/"))
            if target.startswith("/"):
                member = target.lstrip("/")
            if ".." in PurePosixPath(member).parts or member not in workbook.namelist():
                fail("A planilha contém uma referência de aba inválida.")
            root = ET.fromstring(workbook.read(member))
            rows = []
            row_numbers = []
            for row_element in root.findall(f".//{MAIN_NS}sheetData/{MAIN_NS}row"):
                row = []
                for cell in row_element.findall(f"{MAIN_NS}c"):
                    index = column_index(cell.attrib.get("r", "A"))
                    if index > 255:
                        fail("A planilha excede o limite de 256 colunas.")
                    while len(row) <= index:
                        row.append("")
                    value_element = cell.find(f"{MAIN_NS}v")
                    value = value_element.text if value_element is not None else ""
                    if cell.attrib.get("t") == "s" and value:
                        value = shared_strings[int(value)]
                    elif cell.attrib.get("t") == "inlineStr":
                        value = "".join(node.text or "" for node in cell.iter(f"{MAIN_NS}t"))
                    row[index] = value or ""
                rows.append(row)
                row_numbers.append(int(row_element.attrib.get("r", len(row_numbers) + 1)))
                if len(rows) > 25001:
                    fail("A aba excede o limite de 25.000 linhas.")
            sheets.append({"name": sheet.attrib.get("name", ""), "rows": rows, "row_numbers": row_numbers})
        return {"sheets": sheets}


if __name__ == "__main__":
    if len(sys.argv) != 2:
        fail("Informe o caminho da planilha .xlsm.")
    try:
        print(json.dumps(read_workbook(sys.argv[1]), ensure_ascii=False))
    except (OSError, KeyError, ValueError, zipfile.BadZipFile, ET.ParseError, IndexError) as error:
        fail(f"Não foi possível ler a planilha .xlsm: {error}")
