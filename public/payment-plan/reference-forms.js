// Print grids adapted from the MGI Finance Application Report and Settlement forms.
const escape = (value) => String(value ?? '').replace(/[&<>"']/g, char => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
})[char]);
const parts = (value) => [...new Set((Array.isArray(value) ? value : [value]).filter(Boolean))];
const number = (value) => new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format(value);
const money = (value, currency) => (currency === 'IDR' ? 'Rp ' : escape(currency) + ' ') + number(value);
const image = (url, name) => `<img src="${escape(url)}" alt="${escape(name)}">`;
const date = (value, header = false) => {
    const [year, month, day] = String(value || '').slice(0, 10).split('-');
    const y = escape((header ? year.slice(-2) : year) || '____');
    const m = month ? Number(month) : '__';
    const d = day ? Number(day) : '__';
    return header
        ? `<span class="request-header-date"><span>${y} Tahun/Years/年 ${m} Bulan/Month/</span><span>月 ${d} Hari/Days/日</span></span>`
        : `<span class="reference-date">${y} Tahun/Years 年 ${m} Bulan/Month/月 ${d} Hari/Days/日</span>`;
};

const printLanguages = [
    ['id', 'id', 'Indonesia', 'Terjemahan belum tersedia'],
    ['en', 'en', 'English', 'Translation unavailable'],
    ['zh_CN', 'zh-CN', '简体中文', '暂无译文'],
];
const previewText = (translations, field, original) => {
    const row = translations?.fields?.[field];
    return row ? printLanguages.map(([key]) => row[key]).filter(Boolean) : parts(original);
};

function requestForm(p, files, translations) {
    const images = files.filter(file => file.image).slice(0, 2);
    const subjects = previewText(translations, 'subject', p.subject);
    const purposes = previewText(translations, 'purpose', p.purpose);
    const brief = (values, limit) => values.map(value => escape(value.slice(0, limit) + (value.length > limit ? '…' : '')));
    const subject = brief(subjects, 84).map(value => `<div>${value}</div>`).join('');
    const purposeLimit = images.length ? 100 : 500;
    const purpose = brief(purposes, purposeLimit).join('　');
    const appendix = Boolean(Object.keys(translations?.fields || {}).length) || files.length > images.length || subjects.some(value => value.length > 84)
        || purposes.some(value => value.length > purposeLimit);
    const department = /^(admin_hr|administrasi|administration|hrd)$/i.test(p.department)
        ? '<span>Dept.</span><span>Administrasi/Department</span><span>of Administration/行政部</span>'
        : escape(p.department || '—');
    const signature = (label, decision, director = false) => `
        <div class="request-form-signature ${director ? 'request-form-director' : 'request-form-heads'}">
            <div>${label}</div>
            <div class="request-form-signature-label">Tanda Tangan/signature/签名：</div>
            <div class="request-form-signature-footer">
                <strong>${escape(decision?.actor)}</strong>${director ? '' : '<strong></strong>'}
                ${date(decision?.at || p.requestDate)}
            </div>
        </div>`;

    return `<article class="printsheet reference-request">
        <section class="request-form-first">
            <header><h2>FORMULIR LAPORAN PERMOHONAN/ APPLICATION REPORT FORM(请示报告单)</h2></header>
            <table class="request-reference-grid">
                <colgroup><col style="width:20.65%"><col style="width:23.25%"><col style="width:24.6%"><col style="width:31.5%"></colgroup>
                <tbody>
                    <tr class="request-department-row">
                        <td><span>Departemen Pemohon/</span><span>Applicant Department/</span><span>请示部门</span></td>
                        <td>${department}</td>
                        <td><span>Departemen Pemohon/</span><span>Applicant Department</span><span>/请示日期</span></td>
                        <td>${date(p.requestDate, true)}</td>
                    </tr>
                    <tr class="request-subject-row"><td><div>Perihal / Subject</div><div>主　题</div></td><td colspan="3">${subject}</td></tr>
                    <tr><td colspan="4" class="request-body-cell"><div class="reference-request-body">
                        <div class="request-content">
                            <p>Kepada Direktur Utama / Dear President Director / 致总经理：</p>
                            <p>${purpose}</p>
                            <p>${p.stage === 'dp' ? 'Total Uang Muka / Total DP Amount / 首付款总额' : 'Jumlah Total / Total Amount / 总额'} <mark>${escape(p.currency)} ${number(p.amount)}</mark></p>
                            <p>Mohon persetujuan / Kindly review and approve / 妥否，请批示。</p>
                        </div>
                        ${appendix ? '<div class="request-continuation">Rincian lengkap di lampiran / See supporting details / 详见附件</div>' : ''}
                        ${images.length ? `<div class="request-inline-images ${images.length === 1 ? 'single' : ''}">
                            ${images.map(file => `<figure>${image(file.image, file.name)}</figure>`).join('')}
                        </div>` : ''}
                        <div class="reference-requester"><span>Pemohon/applicant/请示人签名： <strong>${escape(p.createdName)}</strong></span>${date(p.requestDate)}</div>
                    </div></td></tr>
                </tbody>
            </table>
        </section>
        <section class="request-form-approvals">
            ${signature('Kepala Departemen/ Head of Department/部门领导：', p.managerAcknowledgement)}
            ${signature('Persetujuan Direktur Utama/Approval by the President Director/总经理批示：', p.requestApproval, true)}
        </section>
    </article>`;
}

const label = (id, en, zh) => `<span class="reference-label">${id}/${en}<span lang="zh-CN">（${zh}）</span></span>`;
const compact = (text) => `<span class="reference-label">${text}</span>`;
const choice = (checked, id, en, zh) => `<span class="reference-choice"><span class="reference-check${checked ? ' is-checked' : ''}" aria-label="${checked ? 'Dipilih' : 'Tidak dipilih'}"></span> ${label(id, en, zh)}</span>`;
const cell = (html = '', span = 1, rows = 1, className = '') => ({ html, span, rows, className });

function approval(title, signature, rows, prepared = false) {
    const note = prepared ? '<div class="paper-signature-note">Disiapkan oleh / Prepared by / 编制人</div>' : '';
    const time = signature?.at
        ? escape(new Date(signature.at).toLocaleString('id-ID', { timeZone: 'Asia/Jakarta' }))
        : 'Tanggal/Date/日期: ______';
    return [
        cell(compact(title), 1, rows, 'approval-label'),
        cell(`<div class="paper-signature">${note}<div class="hand-signature-space"></div>
            <div class="signature-identity"><strong>${escape(signature?.actor) || 'Nama/Name/姓名: ______'}</strong>
            <small>${time}</small></div></div>`, 1, rows, 'approval-value'),
    ];
}

// Fixed coordinates preserve the merged-cell geometry when translated text wraps.
function settlementGrid(rows) {
    const widths = [16.82466991, 8.60707484, 8.60707484, 8.60707484, 6.80733592, 5.86787648,
        2.58083845, 3.12867812, 5.94705643, 2.97245822, 14.15656852, 14.48517429, 1.40811916];
    const heights = [18.95, 35.1, 24.95, 24.95, 39.95, 98.603, 80.1, 48, 39.95, 35.1, 35.1, 59.8235, 49.9235, 45, 35.1, 45];
    const positions = (weights, length) => {
        const total = weights.reduce((sum, weight) => sum + weight, 0);
        return weights.reduce((edges, weight, index) => {
            edges.push(edges[index] + weight / total * length);
            return edges;
        }, [0]);
    };
    const x = positions(widths, 282.56);
    const y = positions(heights, 193.1);
    const occupied = widths.map(() => 0);
    return rows.map((row, i) => {
        let col = 0;
        const cells = row.map(({ html, span, rows, className }) => {
            while (occupied[col] > i) col++;
            const start = col;
            col += span;
            occupied.fill(i + rows, start, col);
            const width = x[col] - x[start];
            const height = y[i + rows] - y[i];
            return `<td colspan="${span}" rowspan="${rows}" class="${className}" data-excel-column="${String.fromCharCode(66 + start)}"
                style="left:${x[start]}mm;top:${y[i]}mm;width:${width}mm;height:${height}mm"><div class="reference-cell">${html}</div></td>`;
        });
        return `<tr>${cells.join('')}</tr>`;
    }).join('');
}

function paymentRequester(payment) {
    const time = payment.createdAt ? new Date(payment.createdAt).toLocaleString('id-ID', { timeZone: 'Asia/Jakarta' }) : '';
    return [payment.createdName, time].filter(Boolean).join(' · ');
}

function settlementForm(p, files, logo, translations) {
    const s = p.settlement;
    const voucher = s.number || p.doc || '—';
    const invoice = s.invoiceNumber || p.invoice || '—';
    const [year, month, day] = (s.businessDate || p.requestDate || '').split('-');
    const bankFiles = files.filter(file => file.kind === 'request' || file.kind === 'settlement');
    const details = s.lines || p.lines || [];
    const narrative = [previewText(translations, 'purpose', p.purpose).join(' / '),
        'Perihal / Subject / 主题: ' + previewText(translations, 'subject', p.subject).join(' / ')];
    const line = details[0];
    if (line) {
        narrative.push(`1. ${previewText(translations, 'line-0', line.description).join(' / ')} · Kuantitas / Quantity / 数量: ${line.qty ?? '—'} · Harga satuan / Unit price / 单价: ${line.unitPrice == null && line.amount == null ? '—' : money(line.unitPrice ?? line.amount, p.currency)} · Jumlah baris / Line total / 明细金额: ${money(line.total ?? line.amount, p.currency)}`);
    }
    if (details.length > 1) narrative.push('Rincian di lampiran / See annex / 详见附件');
    const narrativeText = narrative.join(' · ');
    const requester = `Pemohon / Requester / 申请人: ${paymentRequester(p)}`;
    const summary = [narrativeText, requester, ''].map((description, i) => [
        cell(`<div class="settlement-line-print ${i ? 'settlement-line-secondary' : ''}">${escape(description.slice(0, 330) + (description.length > 330 ? '…' : ''))}</div>`, 7, 1, 'reference-summary'),
        cell(i === 0 ? money(s.gross, p.currency) : '', 3, 1, 'reference-amount'),
        cell(compact('No. Faktur/Invoice No（发票号）：')), cell(i === 0 ? escape(invoice) : ''),
    ]);
    const rows = [
        [cell(image(logo, 'MAGICASE').replace('<img ', '<img class="company-logo" '), 2, 4, 'reference-logo'), cell('Rincian Permohonan / Request Details / 申请明细 · 1/1', 10, 1, 'reference-support-caption'), cell()],
        [cell('PT MAGICASE GROUP INDONESIA', 10, 1, 'reference-company'), cell()],
        [cell('Formulir Penyelesaian Bisnis/Settlement Form', 10, 1, 'reference-title'), cell()],
        [cell('业务结算单', 5, 1, 'reference-title'), cell(label('Nomor', 'Number', '编号'), 4, 1, 'reference-number'), cell(escape(voucher)), cell()],
        [cell(compact('Ringkasan（Summary摘要）'), 7, 1, 'reference-summary-title'), cell(compact('Jumlah/Amount金额'), 3),
            cell(compact('Nomor Pesanan/ Order No（订单号）：')), cell(escape(p.po || '—')), cell('版<br>本<br>2<br>0<br>2<br>6<br>版', 1, 12, 'reference-version')],
        ...summary,
        [cell(compact('Total (合计)：')), cell(money(s.gross, p.currency), 9, 1, 'reference-total'),
            ...approval('Persetujuan - Departemen Penggantian Biaya（Approval - Reimbursement Department报销部门）', p.managerAcknowledgement, 3)],
        [cell(label('Nama Penerima', 'Payee Name', '收款名称')), cell(escape(p.payee), 9, 1, 'reference-bank')],
        [cell(compact('Nama Bank/Bank Name（开户银行）')), cell(escape(p.recipientBank || '—'), 9, 1, 'reference-bank')],
        [cell(compact('Nomor Rekening Bank/Bank Account Number（银行账号）')), cell(escape(p.recipientAccount || '—'), 9, 1, 'reference-bank'),
            ...approval('Persetujuan - Departemen Keuangan（Approval - Finance Department财务部门）', { actor: s.preparedName, at: s.preparedAt }, 2, true)],
        [cell(compact('Tanggal Bisnis/Business Date（业务日期）')), cell(escape(year)), cell('年'), cell(escape(month)), cell('月'), cell(escape(day)), cell('日'),
            cell(label('Lamp.', 'Att.', '附件'), 1, 1, 'reference-attachments'), cell(bankFiles.length), cell(label('file', 'files', '张'), 1, 1, 'reference-attachments')],
        [cell(compact('Jenis Dokumen/Document Type（单据类型）')), cell(choice(p.category !== 'reimbursement', 'Permintaan Pembayaran', 'Payment Request', '请款')),
            cell(choice(p.category === 'reimbursement', 'Penggantian Biaya', 'Reimbursement', '报销')), cell(choice(false, 'Dibukukan', 'On Account', '挂账')),
            cell('—'), cell(label('Tahun/Bulan', 'Year/Month', '年月'), 2), cell(escape([year, month].join('')), 3),
            ...approval('Persetujuan - Manajer Umum（Approval - General Manager（总经理）：', p.bankRelease, 3)],
        [cell(label('Jenis Bisnis', 'Business Type', '业务类型')), cell(choice(p.stage !== 'dp', 'Pembayaran', 'Payment', '付款')),
            cell(choice(p.stage === 'dp', 'Pembayaran Di Muka', 'Prepayment', '预付')), cell(choice(false, 'Koreksi Buku', 'Set Off', '冲账')),
            cell('—'), cell(label('Departemen', 'Department', '部门'), 2), cell(escape(p.department || '—'), 3)],
        [cell(label('Metode Pembayaran', 'Payment Method', '付款方式')), cell(choice(true, 'Perbankan Online', 'Online Banking', '网银')),
            cell(choice(false, 'Cek', 'Cheque', '支票')), cell(choice(false, 'Tunai', 'Cash', '现金')), cell(choice(false, 'Lainnya', 'Other', '其他')),
            cell(label('Nomor', 'Number', '编号'), 2), cell(escape(p.doc), 3)],
    ];
    return `<article class="printsheet reference-settlement"><table class="settlement-reference-grid"><tbody>${settlementGrid(rows)}</tbody></table></article>`;
}

function attachments(p, files, logo) {
    if (!files.length) return '';
    const gallery = files.filter(file => file.image).map(file =>
        `<figure>${image(file.image, file.name)}<figcaption>${escape(file.name)}</figcaption></figure>`).join('');
    const rows = files.map(file => `<tr><td><a href="${escape(file.url)}">${escape(file.name)}</a></td>
        <td>${escape(file.sha256)} · ${escape(file.date)}</td></tr>`).join('');
    return `<article class="printsheet attachmentappendix">
        <div class="company-print-header">${image(logo, 'MAGICASE')}<div><strong>PT. MAGICASE GROUP INDONESIA</strong>
            <small>MGI Rencana Pembayaran<br>MGI Payment Plan<br>MGI 付款计划</small></div></div>
        <h2>Lampiran gambar &amp; indeks dokumen<br>Image attachments &amp; document index<br>图片附件和文件索引</h2>
        <p>${escape(p.doc)}</p>${gallery ? `<div class="printimages">${gallery}</div>` : ''}
        <table><thead><tr><th>Nomor dokumen<br>Document number<br>文件编号</th>
            <th>Referensi persetujuan / Bank / dokumen<br>Approval / bank / document reference<br>审批／银行／文件参考</th></tr></thead>
            <tbody>${rows}</tbody></table>
    </article>`;
}

function fullDetails(payment, request, files) {
    const lines = payment.lines || [];
    const requestImages = files.filter(file => file.image);
    const terms = [...parts(payment.subject), ...parts(payment.purpose)];
    const needsAnnex = request
        ? terms.some(term => term.length > 84)
        : lines.length > 1 || terms.some(term => term.length > 84)
            || lines.some(line => parts(line.description).some(value => value.length > 108));
    const appendixFiles = request && requestImages.length === files.length ? requestImages.slice(2) : files;
    const text = needsAnnex ? `<article class="printsheet reference-annex"><h2>Rincian Permohonan / Request Details / 申请明细</h2>
        <p>${escape(payment.doc)}</p>${terms.map(term => `<p class="full-description">${escape(term)}</p>`).join('')}
        <ol>${lines.map(line => `<li class="full-description">${escape(parts(line.description).join(' / '))}
            · ${escape(line.qty)} × ${money(line.unitPrice, payment.currency)} = ${money(line.total, payment.currency)}</li>`).join('')}</ol>
    </article>` : '';
    return { text, appendixFiles };
}

function translationPages(translations, payment) {
    const fields = Object.entries(translations?.fields || {});
    if (!fields.length) return '';
    const titles = {
        department: 'Divisi / Department / 部门',
        subject: 'Perihal / Subject / 主题',
        purpose: 'Tujuan / Purpose / 用途',
    };
    const sections = [];
    for (const [key, values] of fields) {
        const heading = titles[key] || 'Item / Item / 明细 ' + (Number(key.slice(5)) + 1);
        const texts = printLanguages.map(([locale]) => Array.from(values[locale] || ''));
        const pages = Math.max(1, ...texts.map(chars => Math.ceil(chars.length / 440)));
        for (let page = 0; page < pages; page++) {
            const lines = printLanguages.map(([locale, lang, title, missing], i) => {
                const segment = texts[i].slice(page * 440, (page + 1) * 440).join('');
                if (!segment && page > 0) return '';
                return `<p lang="${lang}" class="translation-line"><strong>${title}</strong> ${escape(segment || missing)}</p>`;
            }).join('');
            const continuation = pages > 1 ? ` · ${page + 1}/${pages}` : '';
            sections.push(`<section class="translation-section"><h3>${heading}${continuation}</h3>${lines}</section>`);
        }
    }
    const sheets = [];
    for (let i = 0; i < sections.length; i += 2) {
        sheets.push(`<article class="printsheet reference-annex reference-translations">
            <h2>Rincian Tiga Bahasa / Trilingual Details / 三语明细</h2>
            <p>${escape(payment.doc)}</p>${sections.slice(i, i + 2).join('')}</article>`);
    }
    return sheets.join('');
}

export async function showReferenceForm({ form, payment, files, logo, portraitSettlement = false, translations = null }) {
    const area = document.getElementById('printArea');
    const button = document.getElementById('print-form');
    const error = document.getElementById('reference-error');
    const request = form === 'request';
    const { text, appendixFiles } = fullDetails(payment, request, files);
    let annex = '';
    for (let offset = 0; offset < appendixFiles.length; offset += 4) {
        annex += attachments(payment, appendixFiles.slice(offset, offset + 4), logo);
    }
    area.innerHTML = (request ? requestForm(payment, files, translations) : settlementForm(payment, files, logo, translations))
        + text + translationPages(translations, payment) + annex;
    if (portraitSettlement && !request) {
        for (const sheet of [...area.children]) {
            const page = document.createElement('div');
            page.className = 'erp-rotated-print-page';
            sheet.before(page);
            page.append(sheet);
        }
    }
    const images = [...area.querySelectorAll('img')];
    await Promise.allSettled(images.map(img => img.decode()));
    await document.fonts.ready;
    if (images.some(img => !img.naturalWidth)) {
        error.textContent = 'Lampiran gambar tidak dapat dimuat. Muat ulang halaman sebelum mencetak.';
        error.hidden = false;
        return;
    }
    const requestSheet = area.querySelector('.reference-request');
    if (requestSheet) {
        area.classList.add('measure-request-print');
        const originalHeight = requestSheet.getBoundingClientRect().height;
        area.classList.remove('measure-request-print');
        const usableHeight = 251 * 96 / 25.4;
        requestSheet.style.setProperty('--request-print-zoom', Math.min(.94, usableHeight / originalHeight));
    }
    const fitSettlementCells = () => {
        area.querySelectorAll('.settlement-reference-grid .reference-cell').forEach(cell => {
            const text = [cell, ...cell.querySelectorAll('.settlement-line-print, strong, small, .reference-label')];
            for (let round = 0; round < 12 && (cell.scrollHeight > cell.clientHeight + 1
                || cell.scrollWidth > cell.clientWidth + 1); round++) {
                for (const node of text) {
                    const size = parseFloat(getComputedStyle(node).fontSize);
                    node.style.fontSize = Math.max(7, size * .92) + 'px';
                }
            }
        });
    };
    fitSettlementCells();
    window.addEventListener('beforeprint', fitSettlementCells);
    button.disabled = false;
    button.addEventListener('click', () => window.print());
}
