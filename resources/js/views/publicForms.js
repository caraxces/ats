/*
 * Trang làm bài kiểm tra / biểu mẫu nhân sự mới — không cần đăng nhập. Chỉ có câu hỏi (server không bao giờ
 * trả đáp án ở đây); người làm nhập email công ty để phiếu gắn đúng hồ sơ trong danh bạ.
 */
import { get, post } from '../core/api.js';
import { $, esc, showFieldErrors, submitting } from '../core/dom.js';

export async function renderPublicForms({ params }) {
  const root = $('root');
  let forms;
  try { forms = (await get('/newhire-forms/catalog')).forms; } catch (err) {
    root.innerHTML = `<div class="auth-card pf"><p>${esc(err.message)}</p></div>`;
    return;
  }
  const draw = (code) => {
    // Link gửi nhân viên dùng mã ngắn: /bai-kiem-tra?form=F.02
    const f = forms.find((x) => x.code === code || (code && x.code.includes(`-${code}-`))) || forms[0];
    root.innerHTML = `<div class="auth-card pf">
      <h1>HELIDIRECT</h1>
      <div class="brandsub" style="margin:0 0 18px;padding:0;border:0">Bài kiểm tra & biểu mẫu nhân sự mới</div>
      <form id="fPf" novalidate>
        <div class="field"><label for="pfForm">Biểu mẫu</label><select id="pfForm">
          ${forms.map((x) => `<option value="${esc(x.code)}" ${x.code === f.code ? 'selected' : ''}>${esc(x.title)}</option>`).join('')}</select>
          <div class="meta">${esc(f.code)} · ${esc(f.hint)}</div></div>
        <div class="field"><label for="email">Email công ty của bạn *</label>
          <input id="email" type="email" autocomplete="email" placeholder="ban@helidirect.com" value="${esc(params.email || '')}"></div>
        ${f.items.map((it, i) => `<div class="field pf-item" data-i="${i}">
          <label>${esc(it.type === 'custom' ? `Câu ${it.no} — câu hỏi quản lý (LM1) đặt theo vai trò của bạn` : it.no ? `Câu ${it.no}. ${it.q}` : it.q)}</label>
          ${it.type === 'custom' ? '<input data-q placeholder="Ghi lại câu hỏi">' : ''}
          ${it.type === 'scale' ? `<select data-s><option value="">Điểm 1–5</option>${[1, 2, 3, 4, 5].map((n) => `<option>${n}</option>`).join('')}</select>` : ''}
          <textarea data-a rows="${f.kind === 'report' ? 3 : 2}" placeholder="${it.type === 'scale' || it.type === 'comment' ? 'Góp ý' : 'Trả lời'}"></textarea>
        </div>`).join('')}
        <div class="msg" id="pfMsg" role="alert"></div>
        <button class="btn primary" id="pfSend" style="width:100%">Nộp phiếu</button>
      </form></div>`;
    $('pfForm').onchange = () => {
      const email = $('email').value;
      draw($('pfForm').value);
      $('email').value = email;
    };
    $('fPf').onsubmit = (ev) => {
      ev.preventDefault();
      const answers = [...document.querySelectorAll('.pf-item')].map((el) => ({
        a: el.querySelector('[data-a]').value, q: el.querySelector('[data-q]')?.value,
        s: el.querySelector('[data-s]')?.value ? Number(el.querySelector('[data-s]').value) : null,
      }));
      if (!answers.some((a) => a.a.trim() || a.s)) return showMsg('Bạn chưa trả lời câu nào.');
      submitting($('pfSend'), async () => {
        try {
          const r = await post('/newhire-forms/submit', { email: $('email').value.trim(), form_code: f.code, answers });
          root.querySelector('.auth-card').innerHTML = `<h1>HELIDIRECT</h1><p style="margin-top:14px"><b>${esc(r.message)}</b></p>
            <p>${esc(f.title)} — ${esc($('email')?.value || '')}</p><button class="btn" id="pfAgain">Làm biểu mẫu khác</button>`;
          $('pfAgain').onclick = () => draw(f.code);
        } catch (err) {
          showFieldErrors($('fPf'), err);
          showMsg(err.first?.('email') || err.message);
        }
      });
    };
  };
  const showMsg = (t) => { $('pfMsg').textContent = t; };
  draw(params.form);
}
