type PdfColor = readonly [number, number, number];

export type KpiReportPdfData = {
	periodName: string;
	periodRange: string;
	status: string;
	employeeName: string;
	employeeId: string;
	positionName: string;
	orgUnitName: string;
	reviewerName: string;
	reviewerEmployeeId: string;
	printedAt: string;
	finalizedAt: string;
	positionVersion: string;
	formulaVersion: string;
	finalScore: string;
	rating: string;
	ratingLabel: string;
	kpiScore: string;
	kpiWeight: string;
	weightedKpi: string;
	attitudeScore: string;
	attitudePoints: string;
	attitudeWeight: string;
	weightedAttitude: string;
	attitudeMaximum: string;
	penaltyCount: number;
	items: Array<{
		code: string;
		name: string;
		type: string;
		weight: string;
		target: string;
		actual: string;
		achievement: string;
		score: string;
		contribution: string;
		status: string;
	}>;
	attitudes: Array<{
		name: string;
		score: string;
		label: string;
		example: string;
	}>;
	reviewerNote: string;
	actionPlan: string;
};

const PAGE_WIDTH = 595.28;
const PAGE_HEIGHT = 841.89;
const PAGE_MARGIN = 32;
const CONTENT_WIDTH = PAGE_WIDTH - PAGE_MARGIN * 2;
const FOOTER_TOP = 817;

const colors = {
	navy: [0.09, 0.28, 0.47] as PdfColor,
	ink: [0.12, 0.17, 0.24] as PdfColor,
	muted: [0.40, 0.46, 0.54] as PdfColor,
	border: [0.79, 0.82, 0.86] as PdfColor,
	soft: [0.95, 0.96, 0.97] as PdfColor,
	blueSoft: [0.91, 0.94, 0.97] as PdfColor,
	gold: [0.95, 0.75, 0.20] as PdfColor,
	green: [0.08, 0.48, 0.26] as PdfColor,
	greenSoft: [0.90, 0.96, 0.92] as PdfColor,
	red: [0.72, 0.18, 0.18] as PdfColor,
	redSoft: [0.99, 0.92, 0.92] as PdfColor,
	white: [1, 1, 1] as PdfColor
};

function pdfColor(color: PdfColor, stroke = false): string {
	return `${color.map((channel) => channel.toFixed(3)).join(' ')} ${stroke ? 'RG' : 'rg'}`;
}

function normalizePdfText(value: string): string {
	return value
		.replace(/[\r\n\t]+/g, ' ')
		.normalize('NFKD')
		.replace(/[\u0300-\u036f]/g, '')
		.replace(/[\u2018\u2019]/g, "'")
		.replace(/[\u201c\u201d]/g, '"')
		.replace(/[\u2013\u2014]/g, '-')
		.replace(/\u2026/g, '...')
		.replace(/\u00a0/g, ' ')
		.replace(/[^\u0020-\u00ff]/g, '?');
}

function encodePdfText(value: string): string {
	return Array.from(normalizePdfText(value))
		.map((character) => character.charCodeAt(0).toString(16).padStart(2, '0'))
		.join('')
		.toUpperCase();
}

function approximateTextWidth(value: string, fontSize: number, bold = false): number {
	const weight = bold ? 0.54 : 0.50;
	return normalizePdfText(value).length * fontSize * weight;
}

function wrapText(value: string, width: number, fontSize: number, bold = false): string[] {
	const lines: string[] = [];
	let currentLine = '';
	const words = normalizePdfText(value || '-').split(/\s+/).filter(Boolean);

	for (const word of words) {
		const candidate = currentLine ? `${currentLine} ${word}` : word;
		if (currentLine && approximateTextWidth(candidate, fontSize, bold) > width) {
			lines.push(currentLine);
			currentLine = word;
		} else {
			currentLine = candidate;
		}
	}

	if (currentLine) {
		lines.push(currentLine);
	}

	return lines.length ? lines : ['-'];
}

function textCommand(value: string, x: number, topBaseline: number, size: number, font: 'F1' | 'F2', color: PdfColor): string {
	const y = PAGE_HEIGHT - topBaseline;
	return `BT /${font} ${size} Tf ${pdfColor(color)} 1 0 0 1 ${x.toFixed(2)} ${y.toFixed(2)} Tm <${encodePdfText(value)}> Tj ET\n`;
}

function rectangleCommand(x: number, top: number, width: number, height: number, fill: PdfColor, border?: PdfColor): string {
	const y = PAGE_HEIGHT - top - height;
	const borderCommand = border ? `${pdfColor(border, true)} ${x.toFixed(2)} ${y.toFixed(2)} ${width.toFixed(2)} ${height.toFixed(2)} re S\n` : '';
	return `${pdfColor(fill)} ${x.toFixed(2)} ${y.toFixed(2)} ${width.toFixed(2)} ${height.toFixed(2)} re f\n${borderCommand}`;
}

function lineCommand(x1: number, top1: number, x2: number, top2: number, color: PdfColor, width = 0.6): string {
	return `${pdfColor(color, true)} ${width.toFixed(2)} w ${x1.toFixed(2)} ${(PAGE_HEIGHT - top1).toFixed(2)} m ${x2.toFixed(2)} ${(PAGE_HEIGHT - top2).toFixed(2)} l S\n`;
}

function boundedLines(value: string, width: number, size: number, maxLines: number, bold = false): string[] {
	const lines = wrapText(value, width, size, bold);
	if (lines.length <= maxLines) {
		return lines;
	}
	const shortened = lines.slice(0, maxLines);
	shortened[maxLines - 1] = `${shortened[maxLines - 1].replace(/[. ]+$/, '')}...`;
	return shortened;
}

export function buildKpiReportPdf(data: KpiReportPdfData): Blob {
	const pages: string[] = [];
	let pageIndex = -1;
	let cursorY = 0;

	function emit(command: string): void {
		pages[pageIndex] += command;
	}

	function drawText(value: string, x: number, baseline: number, size: number, font: 'F1' | 'F2' = 'F1', color: PdfColor = colors.ink): void {
		emit(textCommand(value, x, baseline, size, font, color));
	}

	function drawRect(x: number, top: number, width: number, height: number, fill: PdfColor, border?: PdfColor): void {
		emit(rectangleCommand(x, top, width, height, fill, border));
	}

	function drawLine(x1: number, top1: number, x2: number, top2: number, color: PdfColor = colors.border, width = 0.6): void {
		emit(lineCommand(x1, top1, x2, top2, color, width));
	}

	function drawWrapped(value: string, x: number, top: number, width: number, size: number, color: PdfColor, font: 'F1' | 'F2' = 'F1', maxLines = 3, lineHeight = size + 2): number {
		const lines = boundedLines(value, width, size, maxLines, font === 'F2');
		lines.forEach((line, index) => drawText(line, x, top + size + index * lineHeight, size, font, color));
		return lines.length;
	}

	function startPage(): void {
		pages.push('');
		pageIndex = pages.length - 1;
		drawRect(0, 0, PAGE_WIDTH, 65, colors.navy);
		drawText(`RAPOR KINERJA PEGAWAI - ${data.periodName.toUpperCase()}`, PAGE_MARGIN, 19, 9, 'F2', colors.white);
		drawText(data.employeeName, PAGE_MARGIN, 36, 12, 'F2', colors.white);
		drawWrapped(`${data.employeeId} | ${data.positionName} | ${data.orgUnitName}`, PAGE_MARGIN, 41, CONTENT_WIDTH, 7.2, colors.white, 'F1', 2, 8);
		drawText(`PT BPR BKK Jateng (Perseroda) | ${data.periodRange} | ${data.status}`, PAGE_MARGIN, 60, 6.2, 'F1', colors.white);
		cursorY = 76;
	}

	function sectionTitle(title: string, x = PAGE_MARGIN, width = CONTENT_WIDTH): void {
		drawText(title, x, cursorY + 9, 8, 'F2', colors.navy);
		drawLine(x, cursorY + 14, x + width, cursorY + 14, colors.border, 0.45);
		cursorY += 18;
	}

	function ensureSpace(height: number): boolean {
		if (cursorY + height <= FOOTER_TOP - 10) {
			return false;
		}
		startPage();
		return true;
	}

	function drawProfileGrid(): void {
		sectionTitle('A. PROFIL PEGAWAI DAN PENILAI');
		const rowHeight = 20;
		const boxHeight = rowHeight * 3;
		drawRect(PAGE_MARGIN, cursorY, CONTENT_WIDTH, boxHeight, colors.white, colors.border);
		const facts = [
			['Nama Pegawai', data.employeeName, 'Periode', `${data.periodName} (${data.periodRange})`],
			['NIP / Grade', data.employeeId, 'Atasan Penilai', data.reviewerEmployeeId ? `${data.reviewerName} (${data.reviewerEmployeeId})` : data.reviewerName],
			['Jabatan', data.positionName, 'Unit Kerja', data.orgUnitName]
		];
		facts.forEach((row, index) => {
			const top = cursorY + index * rowHeight;
			if (index > 0) {
				drawLine(PAGE_MARGIN, top, PAGE_MARGIN + CONTENT_WIDTH, top);
			}
			if (index % 2 === 0) {
				drawRect(PAGE_MARGIN, top, CONTENT_WIDTH, rowHeight, colors.blueSoft);
			}
			drawText(row[0], PAGE_MARGIN + 6, top + 12, 6.3, 'F2', colors.ink);
			drawWrapped(row[1], PAGE_MARGIN + 86, top + 4, 158, 6.4, colors.ink, 'F1', 2, 7);
			drawText(row[2], PAGE_MARGIN + 270, top + 12, 6.3, 'F2', colors.ink);
			drawWrapped(row[3], PAGE_MARGIN + 340, top + 4, 184, 6.4, colors.ink, 'F1', 2, 7);
		});
		cursorY += boxHeight + 5;
	}

	function drawMetricCard(x: number, width: number, label: string, score: string, detail: string, fill: PdfColor, emphasis = false): void {
		drawRect(x, cursorY, width, 54, fill, colors.border);
		drawText(label.toUpperCase(), x + 7, cursorY + 11, 5.8, 'F2', emphasis ? colors.gold : colors.navy);
		drawText(score, x + 7, cursorY + 29, 14, 'F2', emphasis ? colors.white : colors.ink);
		drawWrapped(detail, x + 7, cursorY + 34, width - 14, 5.4, emphasis ? colors.white : colors.muted, 'F1', 2, 6.5);
	}

	function drawSummary(): void {
		sectionTitle('B. RINGKASAN NILAI');
		const gap = 6;
		const width = (CONTENT_WIDTH - gap * 3) / 4;
		drawMetricCard(PAGE_MARGIN, width, 'Nilai akhir', data.finalScore, `${data.ratingLabel} | Status: ${data.status}`, colors.navy, true);
		drawMetricCard(PAGE_MARGIN + (width + gap), width, 'Skor KPI bisnis', data.kpiScore, `Bobot ${data.kpiWeight}% = ${data.weightedKpi}`, colors.blueSoft);
		drawMetricCard(PAGE_MARGIN + (width + gap) * 2, width, 'Nilai sikap kerja', data.attitudeScore, `${data.attitudePoints}/${data.attitudeMaximum} poin | bobot ${data.attitudeWeight}% = ${data.weightedAttitude}`, colors.blueSoft);
		drawMetricCard(PAGE_MARGIN + (width + gap) * 3, width, 'Grade dan predikat', data.rating, `${data.ratingLabel} | penalti ${data.penaltyCount} indikator`, colors.blueSoft);
		cursorY += 60;
	}

	const columns = [
		{ label: 'INDIKATOR', width: CONTENT_WIDTH * 0.30 },
		{ label: 'BOBOT', width: CONTENT_WIDTH * 0.08 },
		{ label: 'TARGET', width: CONTENT_WIDTH * 0.13 },
		{ label: 'REALISASI', width: CONTENT_WIDTH * 0.13 },
		{ label: 'CAPAIAN', width: CONTENT_WIDTH * 0.10 },
		{ label: 'SKOR', width: CONTENT_WIDTH * 0.09 },
		{ label: 'STATUS', width: CONTENT_WIDTH * 0.17 }
	];

	function drawKpiTableHeader(): void {
		drawRect(PAGE_MARGIN, cursorY, CONTENT_WIDTH, 16, colors.navy);
		let x = PAGE_MARGIN;
		columns.forEach((column) => {
			drawWrapped(column.label, x + 4, cursorY + 3, column.width - 7, 5.5, colors.white, 'F2', 2, 6);
			x += column.width;
		});
		cursorY += 16;
	}

	function drawKpiTable(): void {
		sectionTitle('C. TARGET, REALISASI DAN SKOR PER INDIKATOR');
		drawText(`${data.items.length} indikator`, PAGE_MARGIN + CONTENT_WIDTH - 55, cursorY - 13, 6, 'F1', colors.muted);
		drawKpiTableHeader();
		data.items.forEach((item, index) => {
			const cellValues = [item.name, item.weight, item.target, item.actual, item.achievement, item.contribution, item.status];
			const cellLineCounts = cellValues.slice(1).map((value, cellIndex) => wrapText(value, columns[cellIndex + 1].width - 8, 5.8).length);
			const nameLines = boundedLines(item.name, columns[0].width - 8, 6.2, 2, true);
			const codeLine = boundedLines(`${item.code} | ${item.type}`, columns[0].width - 8, 4.8, 1)[0];
			const rowHeight = Math.max(17, nameLines.length * 6.5 + 5.2 + 6, Math.max(...cellLineCounts) * 7 + 6);
			if (ensureSpace(rowHeight + 16)) {
				sectionTitle('C. TARGET, REALISASI DAN SKOR (LANJUTAN)');
				drawKpiTableHeader();
			}
			const rowTop = cursorY;
			drawRect(PAGE_MARGIN, rowTop, CONTENT_WIDTH, rowHeight, index % 2 === 0 ? colors.white : colors.soft);
			drawLine(PAGE_MARGIN, rowTop + rowHeight, PAGE_MARGIN + CONTENT_WIDTH, rowTop + rowHeight);
			let x = PAGE_MARGIN;
			nameLines.forEach((line, lineIndex) => drawText(line, x + 4, rowTop + 7 + lineIndex * 7, 6.2, 'F2', colors.ink));
			drawText(codeLine, x + 4, rowTop + 9 + nameLines.length * 6.5, 4.8, 'F1', colors.muted);
			x += columns[0].width;
			cellValues.slice(1).forEach((value, cellIndex) => {
				const col = columns[cellIndex + 1];
				const lines = wrapText(value, col.width - 8, 5.8);
				lines.slice(0, Math.max(1, Math.floor((rowHeight - 4) / 7))).forEach((line, lineIndex) => {
					drawText(line, x + 4, rowTop + 8 + lineIndex * 7, 5.8, cellIndex === 4 ? 'F2' : 'F1', colors.ink);
				});
				x += col.width;
			});
			cursorY += rowHeight;
		});
		if (ensureSpace(31)) {
			sectionTitle('C. RINGKASAN KPI (LANJUTAN)');
		}
		drawRect(PAGE_MARGIN, cursorY, CONTENT_WIDTH, 16, colors.soft);
		drawText('TOTAL BOBOT', PAGE_MARGIN + 5, cursorY + 11, 6.2, 'F2');
		drawText(`${(data.items.reduce((total, item) => total + Number(item.weight.replace('%', '').replace(',', '.')), 0)).toFixed(2)}%`, PAGE_MARGIN + 165, cursorY + 11, 6.2, 'F2');
		drawText(`SKOR KPI ${data.kpiScore}`, PAGE_MARGIN + CONTENT_WIDTH - 112, cursorY + 11, 6.2, 'F2');
		cursorY += 19;
		const note = 'Skor indikator mengikuti jenis ukurnya. Kontribusi indikator = skor x bobot. Predikat akhir: A > 100, B >= 91, C >= 81, D >= 70, dan E < 70.';
		drawWrapped(note, PAGE_MARGIN + 2, cursorY, CONTENT_WIDTH - 4, 5.1, colors.muted, 'F1', 2, 6);
		cursorY += 13;
	}

	function drawAttitudeAndNotes(): void {
		const leftWidth = CONTENT_WIDTH * 0.58;
		const gap = 8;
		const rightWidth = CONTENT_WIDTH - leftWidth - gap;
		const leftTitle = 'D. SIKAP KERJA';
		const rightTitle = 'E. CATATAN EVALUASI DAN RENCANA TINDAK LANJUT';
		const attitudeRows = data.attitudes.map((item) => ({
			...item,
			nameLines: wrapText(item.name, 58, 5.7, true),
			metaLines: wrapText(`${item.label}${item.example ? ` | ${item.example}` : ''}`, leftWidth - 112, 4.9)
		}));
		const attitudeHeight = 18 + attitudeRows.reduce((height, item) => height + Math.max(20, item.nameLines.length * 6.7 + Math.min(2, item.metaLines.length) * 5.8 + 4), 0);
		const noteLines = [
			{ label: 'Catatan atasan', value: data.reviewerNote || 'Belum ada catatan evaluasi.' },
			{ label: 'Rencana tindak lanjut', value: data.actionPlan || 'Belum ada rencana tindak lanjut yang dicatat.' }
		].map((item) => ({ ...item, lines: boundedLines(item.value, rightWidth - 18, 5.8, 5) }));
		const notesHeight = 23 + noteLines.reduce((height, item) => height + 11 + item.lines.length * 7.5 + 7, 0);
		const panelHeight = Math.max(attitudeHeight, notesHeight);
		ensureSpace(panelHeight + 68);
		drawText(leftTitle, PAGE_MARGIN, cursorY + 9, 8, 'F2', colors.navy);
		drawText(rightTitle, PAGE_MARGIN + leftWidth + gap, cursorY + 9, 7.2, 'F2', colors.navy);
		drawLine(PAGE_MARGIN, cursorY + 14, PAGE_MARGIN + leftWidth, cursorY + 14, colors.border, 0.45);
		drawLine(PAGE_MARGIN + leftWidth + gap, cursorY + 14, PAGE_MARGIN + CONTENT_WIDTH, cursorY + 14, colors.border, 0.45);
		cursorY += 18;

		const panelTop = cursorY;
		drawRect(PAGE_MARGIN, panelTop, leftWidth, panelHeight, colors.white, colors.border);
		drawRect(PAGE_MARGIN + leftWidth + gap, panelTop, rightWidth, panelHeight, colors.white, colors.border);
		drawRect(PAGE_MARGIN, panelTop, leftWidth, 16, colors.blueSoft);
		drawRect(PAGE_MARGIN + leftWidth + gap, panelTop, rightWidth, 16, colors.blueSoft);
		drawText('NILAI', PAGE_MARGIN + 5, panelTop + 11, 5.2, 'F2', colors.navy);
		drawText('SKOR', PAGE_MARGIN + leftWidth - 43, panelTop + 11, 5.2, 'F2', colors.navy);
		drawText('CONTOH PERILAKU / CATATAN', PAGE_MARGIN + 64, panelTop + 11, 5.2, 'F2', colors.navy);
		let rowY = panelTop + 16;
		attitudeRows.forEach((item, index) => {
			const rowHeight = Math.max(20, item.nameLines.length * 7 + Math.min(2, item.metaLines.length) * 6 + 4);
			if (index > 0) {
				drawLine(PAGE_MARGIN, rowY, PAGE_MARGIN + leftWidth, rowY);
			}
			item.nameLines.slice(0, 2).forEach((line, lineIndex) => drawText(line, PAGE_MARGIN + 5, rowY + 7 + lineIndex * 6.7, 5.7, 'F2', colors.ink));
			drawText(item.score, PAGE_MARGIN + leftWidth - 43, rowY + 8, 5.8, 'F2', colors.ink);
			drawWrapped(`${item.label}${item.example ? ` | ${item.example}` : ''}`, PAGE_MARGIN + 104, rowY + 2, leftWidth - 112, 4.9, colors.muted, 'F1', 2, 5.8);
			rowY += rowHeight;
		});
		let noteY = panelTop + 22;
		for (const item of noteLines) {
			drawText(item.label, PAGE_MARGIN + leftWidth + gap + 7, noteY + 5, 5.8, 'F2', colors.ink);
			noteY += 8;
			item.lines.forEach((line) => {
				drawText(line, PAGE_MARGIN + leftWidth + gap + 7, noteY + 5, 5.5, 'F1', colors.muted);
				noteY += 7.5;
			});
			noteY += 6;
		}
		cursorY = panelTop + panelHeight + 8;
	}

	function drawSignatures(): void {
		if (ensureSpace(57)) {
			sectionTitle('PENGESAHAN');
		}
		const gap = 18;
		const signatureWidth = (CONTENT_WIDTH - gap) / 2;
		drawLine(PAGE_MARGIN, cursorY + 2, PAGE_MARGIN + signatureWidth, cursorY + 2, colors.border, 0.75);
		drawLine(PAGE_MARGIN + signatureWidth + gap, cursorY + 2, PAGE_MARGIN + CONTENT_WIDTH, cursorY + 2, colors.border, 0.75);
		drawText('Dinilai oleh (Atasan Langsung)', PAGE_MARGIN + 4, cursorY + 11, 5.5, 'F1', colors.muted);
		drawText('Diterima oleh (Pegawai)', PAGE_MARGIN + signatureWidth + gap + 4, cursorY + 11, 5.5, 'F1', colors.muted);
		drawText(data.reviewerName, PAGE_MARGIN + 4, cursorY + 25, 6.5, 'F2', colors.ink);
		drawText(data.employeeName, PAGE_MARGIN + signatureWidth + gap + 4, cursorY + 25, 6.5, 'F2', colors.ink);
		drawText(`Final: ${data.finalizedAt || 'Belum tercatat'}`, PAGE_MARGIN + 4, cursorY + 35, 5.2, 'F1', colors.muted);
		drawText('Konfirmasi penerimaan: Belum tercatat', PAGE_MARGIN + signatureWidth + gap + 4, cursorY + 35, 5.2, 'F1', colors.muted);
		cursorY += 44;
	}

	startPage();
	drawProfileGrid();
	drawSummary();
	drawKpiTable();
	drawAttitudeAndNotes();
	drawSignatures();

	for (let index = 0; index < pages.length; index += 1) {
		pageIndex = index;
		drawLine(PAGE_MARGIN, FOOTER_TOP - 6, PAGE_WIDTH - PAGE_MARGIN, FOOTER_TOP - 6, colors.border, 0.45);
		drawText(`Tera | Rapor Kinerja Pegawai | ${data.positionVersion} | ${data.formulaVersion} | Dicetak ${data.printedAt}`, PAGE_MARGIN, FOOTER_TOP + 4, 5, 'F1', colors.muted);
		drawText(`Halaman ${index + 1}/${pages.length}`, PAGE_WIDTH - PAGE_MARGIN - 55, FOOTER_TOP + 4, 5, 'F1', colors.muted);
	}

	return new Blob([createPdfDocument(pages)], { type: 'application/pdf' });
}

function createPdfDocument(pages: string[]): string {
	const objects: string[] = [];
	objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
	objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
	objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
	objects[5] = '<< /Title (Tera - Rapor Kinerja Pegawai) /Creator (Tera KPI) >>';
	const pageIds: number[] = [];

	pages.forEach((content, index) => {
		const pageId = 6 + index * 2;
		const contentId = pageId + 1;
		pageIds.push(pageId);
		objects[pageId] = `<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${PAGE_WIDTH.toFixed(2)} ${PAGE_HEIGHT.toFixed(2)}] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ${contentId} 0 R >>`;
		objects[contentId] = `<< /Length ${content.length} >>\nstream\n${content}endstream`;
	});

	objects[2] = `<< /Type /Pages /Kids [${pageIds.map((id) => `${id} 0 R`).join(' ')}] /Count ${pageIds.length} >>`;
	let document = '%PDF-1.4\n';
	const offsets: number[] = [0];
	for (let id = 1; id < objects.length; id += 1) {
		offsets[id] = document.length;
		document += `${id} 0 obj\n${objects[id]}\nendobj\n`;
	}
	const crossReferenceOffset = document.length;
	document += `xref\n0 ${objects.length}\n0000000000 65535 f \n`;
	for (let id = 1; id < objects.length; id += 1) {
		document += `${offsets[id].toString().padStart(10, '0')} 00000 n \n`;
	}
	document += `trailer\n<< /Size ${objects.length} /Root 1 0 R /Info 5 0 R >>\nstartxref\n${crossReferenceOffset}\n%%EOF`;
	return document;
}
