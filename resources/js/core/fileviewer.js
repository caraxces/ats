/*
 * Xem file ngay trong hệ thống (CV, sau này cả giấy tờ nhân sự), không tải về máy.
 * File lấy qua API có kiểm quyền rồi hiển thị từ bộ nhớ (blob): không có đường dẫn công khai nào.
 *   .pdf  → trình xem PDF có sẵn của trình duyệt
 *   .docx → chuyển sang HTML bằng mammoth, hiện trong khung sandbox (không chạy được script)
 *   .txt  → văn bản
 *   ảnh (.jpg .png .webp .gif) → hiển thị ảnh (vd CCCD chụp)
 */
import { esc, toast } from './dom.js';

const TYPES = {
  pdf: 'application/pdf', docx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', txt: 'text/plain',
  jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', webp: 'image/webp', gif: 'image/gif',
};
const IMAGES = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

async function fetchBlob(url) {
  const res = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/octet-stream, application/json' } });
  if (!res.ok) {
    let msg = `Lỗi ${res.status}`;
    try { msg = (await res.json()).message || msg; } catch { /* không phải JSON */ }
    throw new Error(msg);
  }
  return res.blob();
}

/** Tải file về máy (nút "Tải về"). */
export async function downloadFile(url, filename) {
  const blobUrl = URL.createObjectURL(await fetchBlob(url));
  const a = Object.assign(document.createElement('a'), { href: blobUrl, download: filename || 'file' });
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(blobUrl), 10000);
}

const DOCX_CSS = `body{font:14px/1.6 Averta,"Avenir Next","Segoe UI",Inter,system-ui,sans-serif;color:#222;max-width:820px;margin:24px auto;padding:0 28px}
img{max-width:100%;height:auto}table{border-collapse:collapse}td,th{border:1px solid #ccc;padding:4px 8px}h1,h2,h3{color:#000}`;

/**
 * Mở khung xem file. url = endpoint API trả về file; filename quyết định cách hiển thị.
 */
export function openFileViewer({ url, filename, title }) {
  closeFileViewer();
  const ext = (filename || '').toLowerCase().split('.').pop();
  const wrap = document.createElement('div');
  wrap.id = 'fileViewer';
  wrap.className = 'fv';
  wrap.setAttribute('role', 'dialog');
  wrap.setAttribute('aria-modal', 'true');
  wrap.setAttribute('aria-label', `Xem ${filename || 'file'}`);
  wrap.innerHTML = `<div class="fv-box">
    <header class="fv-head">
      <div class="fv-title"><b>${esc(title || filename || 'File')}</b>${title && filename ? `<span class="meta">${esc(filename)}</span>` : ''}</div>
      <button class="btn sm" id="fvNewTab" hidden>Mở tab mới</button>
      <button class="btn sm" id="fvDownload">Tải về</button>
      <button class="btn ghost" id="fvClose" aria-label="Đóng">✕</button>
    </header>
    <div class="fv-body" id="fvBody"><div class="empty">Đang mở file…</div></div>
  </div>`;
  document.body.appendChild(wrap);

  let blobUrl = null;
  const close = () => {
    document.removeEventListener('keydown', onKey, true);
    if (blobUrl) URL.revokeObjectURL(blobUrl);
    wrap.remove();
  };
  // Esc chỉ đóng khung xem, không đóng drawer ứng viên phía sau.
  const onKey = (e) => { if (e.key === 'Escape') { e.stopPropagation(); close(); } };
  document.addEventListener('keydown', onKey, true);
  wrap.addEventListener('click', (e) => { if (e.target === wrap) close(); });
  wrap.querySelector('#fvClose').onclick = close;
  wrap.querySelector('#fvDownload').onclick = () => downloadFile(url, filename).catch((e) => toast(e.message, 6000));
  wrap.close = close;

  const body = wrap.querySelector('#fvBody');
  (async () => {
    const raw = await fetchBlob(url);
    const blob = TYPES[ext] ? new Blob([raw], { type: TYPES[ext] }) : raw;
    if (!document.body.contains(wrap)) return; // đã đóng trong lúc tải

    if (ext === 'pdf') {
      blobUrl = URL.createObjectURL(blob);
      body.innerHTML = '';
      const frame = Object.assign(document.createElement('iframe'), { src: `${blobUrl}#view=FitH`, title: filename || 'CV' });
      frame.className = 'fv-frame';
      body.appendChild(frame);
      const newTab = wrap.querySelector('#fvNewTab');
      newTab.hidden = false;
      newTab.onclick = () => window.open(blobUrl, '_blank', 'noopener');
    } else if (ext === 'docx') {
      const mod = await import('mammoth');
      const mammoth = mod.default || mod;
      const { value } = await mammoth.convertToHtml({ arrayBuffer: await blob.arrayBuffer() });
      body.innerHTML = '';
      // sandbox rỗng: không script, không form, không điều hướng — HTML từ file chỉ để đọc.
      const frame = Object.assign(document.createElement('iframe'), { title: filename || 'CV' });
      frame.className = 'fv-frame';
      frame.setAttribute('sandbox', '');
      frame.srcdoc = `<!doctype html><meta charset="utf-8"><style>${DOCX_CSS}</style>${value || '<p>(File trống)</p>'}`;
      body.appendChild(frame);
    } else if (IMAGES.includes(ext)) {
      blobUrl = URL.createObjectURL(blob);
      const img = Object.assign(document.createElement('img'), { src: blobUrl, alt: filename || '' });
      img.className = 'fv-img';
      body.replaceChildren(img);
      const newTab = wrap.querySelector('#fvNewTab');
      newTab.hidden = false;
      newTab.onclick = () => window.open(blobUrl, '_blank', 'noopener');
    } else if (ext === 'txt') {
      const pre = document.createElement('pre');
      pre.className = 'fv-text';
      pre.textContent = await blob.text();
      body.replaceChildren(pre);
    } else {
      body.innerHTML = `<div class="empty">Không xem trực tiếp được loại file này. Bấm "Tải về" để mở bằng ứng dụng trên máy.</div>`;
    }
  })().catch((e) => {
    body.innerHTML = `<div class="empty">Không mở được file: ${esc(e.message)}</div>`;
  });

  return wrap;
}

export function closeFileViewer() {
  document.getElementById('fileViewer')?.close?.();
}
