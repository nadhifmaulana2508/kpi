export type WorkbookCell = string | number | null;

export type WorkbookValidation = {
	sqref: string;
	type: 'list' | 'decimal' | 'custom';
	operator?: 'between' | 'greaterThanOrEqual' | 'greaterThan';
	formula1: string;
	formula2?: string;
	allowBlank?: boolean;
	promptTitle?: string;
	prompt?: string;
	errorTitle?: string;
	error?: string;
};

export type PositionKpiWorkbookSheet = {
	name: string;
	rows: WorkbookCell[][];
	headerRow?: number;
	freezeRows?: number;
	columnWidths?: number[];
	filterRange?: string;
	validations?: WorkbookValidation[];
	merges?: string[];
	styledCells?: Record<string, number>;
	rowHeights?: Record<number, number>;
};

const workbookMimeType = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
const encoder = new TextEncoder();

function xmlEscape(value: string): string {
	return value.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
		.replace(/"/g, '&quot;').replace(/'/g, '&apos;');
}

function columnName(columnIndex: number): string {
	let name = '';
	let remaining = columnIndex + 1;

	while (remaining > 0) {
		const digit = (remaining - 1) % 26;
		name = String.fromCharCode(65 + digit) + name;
		remaining = Math.floor((remaining - 1) / 26);
	}

	return name;
}

function cellReference(columnIndex: number, rowIndex: number): string {
	return `${columnName(columnIndex)}${rowIndex + 1}`;
}

function worksheetXml(sheet: PositionKpiWorkbookSheet): string {
	const rowCount = Math.max(sheet.rows.length, 1);
	const columnCount = Math.max(...sheet.rows.map((row) => row.length), 1);
	const lastCell = `${columnName(columnCount - 1)}${rowCount}`;
	const columns = sheet.columnWidths?.length
		? `<cols>${sheet.columnWidths.map((width, index) => `<col min="${index + 1}" max="${index + 1}" width="${width}" customWidth="1"/>`).join('')}</cols>`
		: '';
	const freezePane = sheet.freezeRows
		? `<sheetViews><sheetView workbookViewId="0"><pane ySplit="${sheet.freezeRows}" topLeftCell="A${sheet.freezeRows + 1}" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>`
		: '<sheetViews><sheetView workbookViewId="0"/></sheetViews>';
	const rows = sheet.rows.map((row, rowIndex) => {
		const rowNumber = rowIndex + 1;
		const rowHeight = sheet.rowHeights?.[rowNumber];
		const heightAttribute = rowHeight ? ` ht="${rowHeight}" customHeight="1"` : '';
		const cells = row.map((value, columnIndex) => {
			const reference = cellReference(columnIndex, rowIndex);
			const style = sheet.styledCells?.[reference];
			const styleAttribute = style === undefined ? '' : ` s="${style}"`;

			if (typeof value === 'number' && Number.isFinite(value)) {
				return `<c r="${reference}"${styleAttribute} t="n"><v>${value}</v></c>`;
			}

			if (value === null) {
				return `<c r="${reference}"${styleAttribute}/>`;
			}

			return `<c r="${reference}"${styleAttribute} t="inlineStr"><is><t xml:space="preserve">${xmlEscape(String(value))}</t></is></c>`;
		}).join('');
		return `<row r="${rowNumber}"${heightAttribute}>${cells}</row>`;
	}).join('');
	const validations = sheet.validations?.length
		? `<dataValidations count="${sheet.validations.length}">${sheet.validations.map((validation) => {
			const allowBlank = validation.allowBlank === false ? '0' : '1';
			const operator = validation.operator ? ` operator="${validation.operator}"` : '';
			const secondFormula = validation.formula2 ? `<formula2>${xmlEscape(validation.formula2)}</formula2>` : '';
			const promptTitle = validation.promptTitle ? ` promptTitle="${xmlEscape(validation.promptTitle)}"` : '';
			const prompt = validation.prompt ? ` prompt="${xmlEscape(validation.prompt)}"` : '';
			const errorTitle = validation.errorTitle ? ` errorTitle="${xmlEscape(validation.errorTitle)}"` : '';
			const error = validation.error ? ` error="${xmlEscape(validation.error)}"` : '';
			return `<dataValidation type="${validation.type}"${operator} allowBlank="${allowBlank}" showInputMessage="1" showErrorMessage="1"${promptTitle}${prompt}${errorTitle}${error} sqref="${validation.sqref}"><formula1>${xmlEscape(validation.formula1)}</formula1>${secondFormula}</dataValidation>`;
		}).join('')}</dataValidations>`
		: '';
	const autoFilter = sheet.filterRange ? `<autoFilter ref="${sheet.filterRange}"/>` : '';
	const merges = sheet.merges?.length
		? `<mergeCells count="${sheet.merges.length}">${sheet.merges.map((merge) => `<mergeCell ref="${merge}"/>`).join('')}</mergeCells>`
		: '';

	return `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><dimension ref="A1:${lastCell}"/>${freezePane}<sheetFormatPr defaultRowHeight="20"/>${columns}<sheetData>${rows}</sheetData>${autoFilter}${merges}${validations}<pageMargins left="0.3" right="0.3" top="0.5" bottom="0.5" header="0.2" footer="0.2"/></worksheet>`;
}

function workbookXml(sheets: PositionKpiWorkbookSheet[]): string {
	const sheetEntries = sheets.map((sheet, index) => `<sheet name="${xmlEscape(sheet.name)}" sheetId="${index + 1}" r:id="rId${index + 1}"/>`).join('');
	return `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><bookViews><workbookView/></bookViews><sheets>${sheetEntries}</sheets><calcPr calcId="191029" fullCalcOnLoad="1"/></workbook>`;
}

function workbookRelationshipsXml(sheets: PositionKpiWorkbookSheet[]): string {
	const sheetEntries = sheets.map((_, index) => `<Relationship Id="rId${index + 1}" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet${index + 1}.xml"/>`).join('');
	return `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">${sheetEntries}<Relationship Id="rId${sheets.length + 1}" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>`;
}

function contentTypesXml(sheets: PositionKpiWorkbookSheet[]): string {
	const worksheetEntries = sheets.map((_, index) => `<Override PartName="/xl/worksheets/sheet${index + 1}.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>`).join('');
	return `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>${worksheetEntries}</Types>`;
}

function stylesXml(): string {
	return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="5"><font><sz val="11"/><color rgb="FF202938"/><name val="Aptos"/><family val="2"/></font><font><b/><sz val="16"/><color rgb="FFFFFFFF"/><name val="Aptos Display"/><family val="2"/></font><font><i/><sz val="10"/><color rgb="FF52647A"/><name val="Aptos"/><family val="2"/></font><font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Aptos"/><family val="2"/></font><font><sz val="10"/><color rgb="FF202938"/><name val="Aptos"/><family val="2"/></font></fonts><fills count="5"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF153E68"/><bgColor indexed="64"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFEAF1F8"/><bgColor indexed="64"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFFFF4D6"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left style="thin"><color rgb="FFD5DDE7"/></left><right style="thin"><color rgb="FFD5DDE7"/></right><top style="thin"><color rgb="FFD5DDE7"/></top><bottom style="thin"><color rgb="FFD5DDE7"/></bottom><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="8"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0"><alignment vertical="center"/></xf><xf numFmtId="0" fontId="2" fillId="3" borderId="0" xfId="0"><alignment vertical="center" wrapText="1"/></xf><xf numFmtId="0" fontId="3" fillId="2" borderId="1" xfId="0"><alignment vertical="center" wrapText="1"/></xf><xf numFmtId="0" fontId="4" fillId="4" borderId="1" xfId="0"><alignment vertical="center" wrapText="1"/></xf><xf numFmtId="0" fontId="4" fillId="0" borderId="1" xfId="0"><alignment vertical="top" wrapText="1"/></xf><xf numFmtId="0" fontId="4" fillId="3" borderId="1" xfId="0"><alignment vertical="top" wrapText="1"/></xf><xf numFmtId="0" fontId="4" fillId="0" borderId="0" xfId="0"><alignment vertical="center" wrapText="1"/></xf></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles><dxfs count="0"/><tableStyles count="0" defaultTableStyle="TableStyleMedium2" defaultPivotStyle="PivotStyleLight16"/></styleSheet>';
}

function crc32(bytes: Uint8Array): number {
	let crc = 0xffffffff;
	for (const byte of bytes) {
		crc ^= byte;
		for (let bit = 0; bit < 8; bit += 1) {
			crc = (crc >>> 1) ^ ((crc & 1) ? 0xedb88320 : 0);
		}
	}
	return (crc ^ 0xffffffff) >>> 0;
}

function writeUint16(view: DataView, offset: number, value: number): void {
	view.setUint16(offset, value, true);
}

function writeUint32(view: DataView, offset: number, value: number): void {
	view.setUint32(offset, value, true);
}

function zipStoredFiles(files: Array<{ name: string; content: string }>): Uint8Array {
	const localParts: Uint8Array[] = [];
	const centralParts: Uint8Array[] = [];
	let localOffset = 0;
	const flags = 0x0800;
	const dosDate = 0x0021;

	for (const file of files) {
		const filename = encoder.encode(file.name);
		const content = encoder.encode(file.content);
		const checksum = crc32(content);
		const localHeader = new Uint8Array(30 + filename.length);
		const localView = new DataView(localHeader.buffer);
		writeUint32(localView, 0, 0x04034b50);
		writeUint16(localView, 4, 20);
		writeUint16(localView, 6, flags);
		writeUint16(localView, 8, 0);
		writeUint16(localView, 10, 0);
		writeUint16(localView, 12, dosDate);
		writeUint32(localView, 14, checksum);
		writeUint32(localView, 18, content.length);
		writeUint32(localView, 22, content.length);
		writeUint16(localView, 26, filename.length);
		writeUint16(localView, 28, 0);
		localHeader.set(filename, 30);
		localParts.push(localHeader, content);

		const centralHeader = new Uint8Array(46 + filename.length);
		const centralView = new DataView(centralHeader.buffer);
		writeUint32(centralView, 0, 0x02014b50);
		writeUint16(centralView, 4, 20);
		writeUint16(centralView, 6, 20);
		writeUint16(centralView, 8, flags);
		writeUint16(centralView, 10, 0);
		writeUint16(centralView, 12, 0);
		writeUint16(centralView, 14, dosDate);
		writeUint32(centralView, 16, checksum);
		writeUint32(centralView, 20, content.length);
		writeUint32(centralView, 24, content.length);
		writeUint16(centralView, 28, filename.length);
		writeUint16(centralView, 30, 0);
		writeUint16(centralView, 32, 0);
		writeUint16(centralView, 34, 0);
		writeUint16(centralView, 36, 0);
		writeUint32(centralView, 38, 0);
		writeUint32(centralView, 42, localOffset);
		centralHeader.set(filename, 46);
		centralParts.push(centralHeader);
		localOffset += localHeader.length + content.length;
	}

	const centralSize = centralParts.reduce((total, part) => total + part.length, 0);
	const endRecord = new Uint8Array(22);
	const endView = new DataView(endRecord.buffer);
	writeUint32(endView, 0, 0x06054b50);
	writeUint16(endView, 4, 0);
	writeUint16(endView, 6, 0);
	writeUint16(endView, 8, files.length);
	writeUint16(endView, 10, files.length);
	writeUint32(endView, 12, centralSize);
	writeUint32(endView, 16, localOffset);
	writeUint16(endView, 20, 0);

	const totalSize = localOffset + centralSize + endRecord.length;
	const archive = new Uint8Array(totalSize);
	let cursor = 0;
	for (const part of [...localParts, ...centralParts, endRecord]) {
		archive.set(part, cursor);
		cursor += part.length;
	}
	return archive;
}

export function buildPositionKpiWorkbook(sheets: PositionKpiWorkbookSheet[]): Blob {
	const files = [
		{
			name: '[Content_Types].xml',
			content: contentTypesXml(sheets)
		},
		{
			name: '_rels/.rels',
			content: '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>'
		},
		{
			name: 'xl/workbook.xml',
			content: workbookXml(sheets)
		},
		{
			name: 'xl/_rels/workbook.xml.rels',
			content: workbookRelationshipsXml(sheets)
		},
		{
			name: 'xl/styles.xml',
			content: stylesXml()
		},
		...sheets.map((sheet, index) => ({
			name: `xl/worksheets/sheet${index + 1}.xml`,
			content: worksheetXml(sheet)
		}))
	];
	const bytes = zipStoredFiles(files);
	return new Blob([bytes.buffer as ArrayBuffer], { type: workbookMimeType });
}

export function downloadWorkbook(filename: string, workbook: Blob): void {
	const downloadUrl = URL.createObjectURL(workbook);
	const downloadLink = document.createElement('a');
	downloadLink.href = downloadUrl;
	downloadLink.download = filename;
	document.body.append(downloadLink);
	downloadLink.click();
	downloadLink.remove();
	window.setTimeout(() => URL.revokeObjectURL(downloadUrl), 1000);
}
