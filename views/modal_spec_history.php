<!-- SHARED MODAL: HISTORY PERUBAHAN MASTER SPEC -->
<div id="modal-dtc-spec-history" class="modal" style="display: none; position: fixed; z-index: 9999; inset: 0; background: rgba(2, 6, 23, 0.78); backdrop-filter: blur(5px); align-items: center; justify-content: center; padding: 16px;">
    <div class="modal-content" style="background: var(--bg-card, #0f172a); border: 1px solid rgba(139, 92, 246, 0.35); border-radius: 12px; width: 100%; max-width: 780px; max-height: 85vh; display: flex; flex-direction: column; overflow: hidden; box-shadow: 0 20px 50px rgba(0,0,0,0.65);">
        <div class="modal-header" style="padding: 14px 20px; background: linear-gradient(90deg, rgba(139,92,246,0.2) 0%, transparent 100%); border-bottom: 1px solid rgba(255,255,255,0.1); display: flex; justify-content: space-between; align-items: center;">
            <h3 style="margin: 0; font-size: 15px; font-weight: 800; color: #c4b5fd; display: flex; align-items: center; gap: 8px;">
                <i class="fa-solid fa-clock-rotate-left"></i>
                <span id="dtc-spec-history-title">History Perubahan Master Spec</span>
            </h3>
            <button type="button" id="btn-close-dtc-spec-history" style="background: transparent; border: none; color: #94a3b8; font-size: 18px; cursor: pointer;">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <div id="dtc-spec-history-subtitle" style="padding: 10px 20px; font-size: 12px; color: #cbd5e1; background: rgba(15,23,42,0.55); border-bottom: 1px solid rgba(255,255,255,0.06);"></div>
        <div id="dtc-spec-history-body" style="padding: 14px 20px; overflow-y: auto; flex: 1; font-size: 12px;"></div>
        <div class="modal-footer" style="padding: 12px 20px; background: rgba(15,23,42,0.85); border-top: 1px solid rgba(255,255,255,0.1); display: flex; justify-content: flex-end;">
            <button type="button" id="btn-cancel-dtc-spec-history" style="padding: 6px 16px; font-size: 12px; font-weight: 700; background: rgba(255,255,255,0.1); color: #f8fafc; border: 1px solid rgba(255,255,255,0.18); border-radius: 6px; cursor: pointer;">Tutup</button>
        </div>
    </div>
</div>

<script>
(function () {
    const specFieldLabels = {
        created: 'Master Spec Dibuat',
        remark: 'Catatan / Alasan Perubahan',
        model_name: 'Model Name',
        item_check_name: 'Item Check',
        sub_item_check_name: 'Sub Item Check',
        data_type: 'Data Type',
        line_name: 'Line',
        section_name: 'Section',
        process_name: 'Process',
        measuring_item: 'Measuring Item',
        lsl: 'LSL',
        usl: 'USL',
        target_value: 'Target Value',
        uom: 'UOM',
        target_zst: 'Target ZST',
        target_zlt: 'Target ZLT',
        checkpoints: 'Checkpoints'
    };

    function escSpecHist(str) {
        if (str === null || str === undefined) return '';
        return String(str).replace(/[&<>"']/g, function (m) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m];
        });
    }

    window.openSpecHistoryModal = function (opts) {
        opts = opts || {};
        const modal = document.getElementById('modal-dtc-spec-history');
        const subEl = document.getElementById('dtc-spec-history-subtitle');
        const bodyEl = document.getElementById('dtc-spec-history-body');
        if (!modal || !subEl || !bodyEl) return;

        subEl.innerHTML = opts.subtitle || 'Memuat informasi...';
        bodyEl.innerHTML = '<div style="color:#94a3b8; padding:20px; text-align:center;"><i class="fa-solid fa-circle-notch fa-spin"></i> Memuat riwayat perubahan Master Spec...</div>';
        modal.style.display = 'flex';

        const params = new URLSearchParams();
        if (opts.spec_id) params.set('spec_id', opts.spec_id);
        if (opts.parameter_id) params.set('parameter_id', opts.parameter_id);
        if (opts.month) params.set('month', opts.month);
        if (opts.line_name) params.set('line_name', opts.line_name);
        if (opts.section_name) params.set('section_name', opts.section_name);

        fetch('Script/php/dtc/c_spec_change_log.php?' + params.toString(), { cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (res.status !== 'success') {
                    bodyEl.innerHTML = '<div style="color:#f87171; padding:12px;">' + escSpecHist(res.message || 'Gagal memuat riwayat') + '</div>';
                    return;
                }
                if (!res.data || !res.data.length) {
                    bodyEl.innerHTML = '<div style="color:#94a3b8; padding:24px; text-align:center; font-style:italic;">Belum ada riwayat perubahan Master Spec yang tercatat.</div>';
                    return;
                }

                const isMonthly = (res.mode === 'monthly');
                let html = '<div style="display:flex; flex-direction:column; gap:10px;">';
                res.data.forEach(function (log) {
                    const field = specFieldLabels[log.field_name] || log.field_name;
                    let changeHtml = '';
                    if (log.field_name === 'remark' || log.field_name === 'created') {
                        changeHtml = '<span style="color:#a78bfa; font-weight:700;">' + escSpecHist(field) + '</span>';
                    } else {
                        changeHtml = '<span style="color:#a78bfa; font-weight:700;">' + escSpecHist(field) + '</span>: <span style="color:#f87171;">' + (escSpecHist(log.old_value) || '<i>-</i>') + '</span> <i class="fa-solid fa-arrow-right" style="color:#64748b; font-size:10px;"></i> <span style="color:#34d399;">' + (escSpecHist(log.new_value) || '<i>-</i>') + '</span>';
                    }

                    const specMeta = isMonthly && (log.model_name || log.item_check_name)
                        ? '<div style="margin-bottom:6px; font-size:11px; color:#e2e8f0;"><strong style="color:#38bdf8;">' + escSpecHist(log.model_name || '') + '</strong> &mdash; ' + escSpecHist(log.item_check_name || '') + ' <span style="color:#64748b;">[' + escSpecHist(log.line_name || '') + ' &bull; ' + escSpecHist(log.section_name || '') + ']</span></div>'
                        : '';

                    html += '<div style="background:rgba(15,23,42,0.65); border:1px solid rgba(255,255,255,0.08); border-radius:8px; padding:10px 12px;">'
                        + '<div style="display:flex; justify-content:space-between; gap:8px; margin-bottom:6px; flex-wrap:wrap;">'
                        + '<span style="color:#94a3b8;"><i class="fa-regular fa-user"></i> ' + escSpecHist(log.changed_by_name || '-') + '</span>'
                        + '<span style="color:#64748b; font-size:11px;"><i class="fa-regular fa-clock"></i> ' + escSpecHist(log.changed_at || '') + '</span>'
                        + '</div>'
                        + specMeta
                        + '<div style="margin-bottom:4px;">' + changeHtml + '</div>'
                        + (log.change_reason ? '<div style="background:rgba(245,158,11,0.08); border-left:3px solid #f59e0b; padding:6px 10px; border-radius:0 6px 6px 0; color:#fcd34d; margin-top:4px;"><i class="fa-solid fa-message" style="margin-right:4px;"></i>' + escSpecHist(log.change_reason) + '</div>' : '')
                        + '</div>';
                });
                html += '</div>';
                bodyEl.innerHTML = html;
            })
            .catch(function () {
                bodyEl.innerHTML = '<div style="color:#f87171; padding:12px;">Gagal terhubung ke server.</div>';
            });
    };

    document.addEventListener('click', function (e) {
        const modal = document.getElementById('modal-dtc-spec-history');
        if (!modal) return;
        if (e.target.closest('#btn-close-dtc-spec-history, #btn-cancel-dtc-spec-history') || e.target === modal) {
            modal.style.display = 'none';
        }
    });
    document.addEventListener('keydown', function (e) {
        const modal = document.getElementById('modal-dtc-spec-history');
        if (e.key === 'Escape' && modal && modal.style.display === 'flex') {
            modal.style.display = 'none';
        }
    });
})();
</script>
