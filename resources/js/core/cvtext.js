/*
 * Rút chữ CV trên trình duyệt: .txt (UTF-8 / UTF-16 có BOM), .docx (mammoth),
 * .pdf (pdf.js, tối đa 8 trang). PDF xuống dòng theo hasEOL và chèn dấu cách
 * khi hai mảnh chữ đứng xa — CV nhiều cột hay bị dính. Lỗi ném CvTextError.
 * pdf.js và mammoth tải lười, chỉ khi người dùng chọn đúng loại file.
 */
import pdfWorkerUrl from 'pdfjs-dist/build/pdf.worker.min.mjs?url';

export const CV_ACCEPT = '.pdf,.docx,.txt';
export const CV_MAX_BYTES = 15 * 1024 * 1024;

const PDF_MAX_PAGES = 8;
const PDF_DEADLINE_MS = 25000;
const MIN_TEXT_CHARS = 30;

const MSG = {
  pdf_worker: 'Không tải được công cụ đọc PDF. Tải lại trang hoặc lưu CV dạng .docx.',
  pdf_password: 'PDF này có mật khẩu. Hãy bỏ mật khẩu rồi tải lại.',
  pdf_invalid: 'File PDF hỏng hoặc không đúng định dạng. Hãy xuất lại file PDF.',
  no_text: 'Không đủ chữ trong file (thường gặp ở PDF scan). Hãy dùng file .docx hoặc PDF có chữ.',
  unsupported: 'Định dạng này chưa hỗ trợ. Hãy lưu lại dạng .docx hoặc PDF.',
  read_failed: 'Không đọc được nội dung CV. Hãy thử lại hoặc lưu dạng .docx hoặc PDF.',
};

export class CvTextError extends Error {
  constructor(code, message) {
    super(message);
    this.name = 'CvTextError';
    this.code = code;
  }
}

export async function extractText(file) {
  const name = String(file?.name || '').toLowerCase();
  if (name.endsWith('.txt')) return extractTxt(file);
  if (name.endsWith('.docx')) return extractDocx(file);
  if (name.endsWith('.pdf')) return extractPdf(file);
  throw new CvTextError('unsupported', MSG.unsupported);
}

/** Hộp chọn file dùng một lần. Trả về File hoặc null. */
export function pickFile(accept = CV_ACCEPT) {
  return new Promise((resolve) => {
    const input = document.createElement('input');
    input.type = 'file';
    input.accept = accept;
    input.onchange = () => resolve(input.files[0] || null);
    input.click();
  });
}

async function extractTxt(file) {
  const bytes = await readBytes(file);
  let text;
  try {
    text = new TextDecoder(utf16Encoding(bytes)).decode(bytes);
  } catch {
    throw new CvTextError('read_failed', MSG.read_failed);
  }
  assertEnoughText(text);
  return text;
}

function utf16Encoding(bytes) {
  if (bytes.length >= 2 && bytes[0] === 0xff && bytes[1] === 0xfe) return 'utf-16le';
  if (bytes.length >= 2 && bytes[0] === 0xfe && bytes[1] === 0xff) return 'utf-16be';
  return 'utf-8';
}

async function extractDocx(file) {
  let mammoth;
  try {
    const mod = await import('mammoth');
    mammoth = mod.default || mod;
  } catch {
    throw new CvTextError('read_failed', MSG.read_failed);
  }
  try {
    const bytes = await readBytes(file);
    // Bản trình duyệt đọc arrayBuffer; bản Node của mammoth chỉ nhận buffer.
    const arrayBuffer = bytes.buffer.slice(bytes.byteOffset, bytes.byteOffset + bytes.byteLength);
    const result = await mammoth.extractRawText({ arrayBuffer, buffer: new Uint8Array(arrayBuffer) });
    assertEnoughText(result?.value);
    return result.value;
  } catch (err) {
    if (err instanceof CvTextError) throw err;
    throw new CvTextError('read_failed', MSG.read_failed);
  }
}

async function extractPdf(file) {
  const deadline = Date.now() + PDF_DEADLINE_MS;
  let task = null;
  let doc = null;
  const work = (async () => {
    const pdfjs = await loadPdfjs();
    applyWorkerSrc(pdfjs);
    if (typeof window !== 'undefined') {
      await assertWorkerMime(pdfWorkerUrl, deadline);
      await assertWorkerStarts(pdfWorkerUrl, deadline);
    }
    const bytes = await readBytes(file);
    task = pdfjs.getDocument({ data: bytes });
    doc = await withDeadline(task.promise, deadline, () => stopWorker(task));
    let out = '';
    const last = Math.min(doc.numPages, PDF_MAX_PAGES);
    for (let p = 1; p <= last; p++) {
      const page = await withDeadline(doc.getPage(p), deadline);
      const tc = await withDeadline(page.getTextContent(), deadline);
      out += itemsToText(tc.items) + '\n';
    }
    const text = normalizeSpace(out);
    assertEnoughText(text);
    return text;
  })();
  try {
    return await withDeadline(work, deadline, () => stopWorker(task));
  } catch (err) {
    throw asPdfError(err);
  } finally {
    await releasePdf(doc, task, deadline);
  }
}

async function loadPdfjs() {
  try {
    return await import('pdfjs-dist');
  } catch {
    throw new CvTextError('pdf_worker', MSG.pdf_worker);
  }
}

/** Worker pdf.js: URL do Vite sinh (đổi đuôi .js lúc build — xem vite.config.js). */
function applyWorkerSrc(pdfjs) {
  if (!pdfjs?.GlobalWorkerOptions) throw new CvTextError('pdf_worker', MSG.pdf_worker);
  pdfjs.GlobalWorkerOptions.workerSrc = pdfWorkerUrl;
}

/** MIME text/plain + nosniff làm Worker không bao giờ chạy — báo lỗi ngay, không treo. */
async function assertWorkerMime(url, deadline) {
  if (typeof fetch !== 'function') return;
  let type = '';
  try {
    const abs = new URL(url, window.location.href).href;
    const head = await withDeadline(fetch(abs, { method: 'HEAD' }), deadline);
    if (head?.ok) type = head.headers.get('content-type') || '';
    if (head?.ok && !type) {
      const get = await withDeadline(fetch(abs), deadline);
      if (get?.ok) type = get.headers.get('content-type') || '';
    }
  } catch (err) {
    if (err instanceof CvTextError) throw err;
    return;
  }
  const mime = type.split(';')[0].trim().toLowerCase();
  if (mime && !/(?:java|ecma)script/.test(mime)) {
    throw new CvTextError('pdf_worker', MSG.pdf_worker);
  }
}

/** Sự kiện lỗi của Worker (script không phải JS) phải reject, không để promise treo. */
function assertWorkerStarts(url, deadline) {
  if (typeof Worker === 'undefined') return Promise.resolve();
  return new Promise((resolve, reject) => {
    let worker;
    let settled = false;
    const finish = (err) => {
      if (settled) return;
      settled = true;
      clearTimeout(timer);
      if (worker) {
        worker.onerror = null;
        worker.onmessage = null;
        try { worker.terminate(); } catch { /* bỏ qua */ }
      }
      if (err) reject(err);
      else resolve();
    };
    const onError = (ev) => {
      ev?.preventDefault?.();
      finish(new CvTextError('pdf_worker', MSG.pdf_worker));
    };
    const ms = Math.max(0, deadline - Date.now());
    const timer = setTimeout(() => finish(new CvTextError('read_failed', MSG.read_failed)), ms);
    try {
      worker = new Worker(url, { type: 'module' });
    } catch {
      finish(new CvTextError('pdf_worker', MSG.pdf_worker));
      return;
    }
    worker.onerror = onError;
    worker.onmessage = () => finish(null);
  });
}

function asPdfError(err) {
  if (err instanceof CvTextError) return err;
  const name = err?.name || '';
  if (name === 'PasswordException') return new CvTextError('pdf_password', MSG.pdf_password);
  if (name === 'InvalidPDFException' || name === 'MissingPDFException') {
    return new CvTextError('pdf_invalid', MSG.pdf_invalid);
  }
  if (name === 'ResponseException' && err?.missing) return new CvTextError('pdf_invalid', MSG.pdf_invalid);
  const msg = String(err?.message || '');
  if (/fake worker|workerSrc|pdf\.worker|dynamically imported module|MIME type/i.test(msg)) {
    return new CvTextError('pdf_worker', MSG.pdf_worker);
  }
  return new CvTextError('read_failed', MSG.read_failed);
}

/** Cắt worker ngay. destroy() của pdf.js chờ lệnh Terminate — worker treo thì không bao giờ xong. */
function stopWorker(task) {
  try { task?._worker?.destroy?.(); } catch { /* bỏ qua */ }
  task?.destroy?.().catch(() => {});
}

async function releasePdf(doc, task, deadline) {
  stopWorker(task);
  const job = (async () => {
    try {
      // pdf.js 6 bỏ PDFDocumentProxy.destroy; loadingTask.destroy() tắt worker.
      if (typeof doc?.destroy === 'function') await doc.destroy();
      else await (doc?.loadingTask ?? task)?.destroy?.();
    } catch {
      /* đã giải phóng */
    }
  })();
  const left = Math.max(0, Math.min(400, (deadline ?? 0) - Date.now()));
  await Promise.race([job, new Promise((resolve) => setTimeout(resolve, left))]);
}

/**
 * Ghép mảnh chữ của một trang. hasEOL là xuống dòng; khe ngang lớn thì thêm
 * dấu cách để cột không dính vào nhau; khe nhỏ (cùng một từ) thì nối thẳng.
 */
function itemsToText(items) {
  let text = '';
  let prev = null;
  for (const item of items || []) {
    if (!item || typeof item.str !== 'string') continue;
    if (prev) text += separator(prev, item);
    text += item.str;
    prev = item;
  }
  return text;
}

function separator(prev, item) {
  if (prev.hasEOL) return '\n';
  const a = prev.transform;
  const b = item.transform;
  if (!a || !b || a.length < 6 || b.length < 6) return boundarySpace(prev.str, item.str);
  const size = Math.max(item.height || 0, Math.hypot(b[2] || 0, b[3] || 0), 1);
  if (Math.abs((b[5] || 0) - (a[5] || 0)) > size * 0.5) return '\n';
  const gap = b[4] - (a[4] + (Number(prev.width) || 0));
  if (gap < -size) return '\n';
  if (gap > size * 0.12) return ' ';
  return '';
}

function boundarySpace(left, right) {
  if (!left || !right) return '';
  if (/\s$/.test(left) || /^\s/.test(right)) return '';
  return ' ';
}

function normalizeSpace(text) {
  return String(text)
    .replace(/[^\S\n]+/g, ' ')
    .replace(/[ \t]*\n[ \t]*/g, '\n')
    .replace(/\n{3,}/g, '\n\n')
    .trim();
}

function assertEnoughText(text) {
  const n = String(text ?? '').replace(/\s+/g, ' ').trim().length;
  if (n < MIN_TEXT_CHARS) throw new CvTextError('no_text', MSG.no_text);
}

async function readBytes(file) {
  try {
    return new Uint8Array(await file.arrayBuffer());
  } catch {
    throw new CvTextError('read_failed', MSG.read_failed);
  }
}

function withDeadline(promise, deadline, onTimeout) {
  const ms = deadline - Date.now();
  if (ms <= 0) {
    try { onTimeout?.(); } catch { /* bỏ qua */ }
    return Promise.reject(new CvTextError('read_failed', MSG.read_failed));
  }
  return new Promise((resolve, reject) => {
    let settled = false;
    const timer = setTimeout(() => {
      if (settled) return;
      settled = true;
      try { onTimeout?.(); } catch { /* bỏ qua */ }
      reject(new CvTextError('read_failed', MSG.read_failed));
    }, ms);
    promise.then(
      (value) => {
        if (settled) return;
        settled = true;
        clearTimeout(timer);
        resolve(value);
      },
      (err) => {
        if (settled) return;
        settled = true;
        clearTimeout(timer);
        reject(err);
      },
    );
  });
}
