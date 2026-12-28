window.createAksaraModeration = function ({ $, api, htmlSafe, setFeature, showToast, token }) {
    let photoUrl = null;

    // Menampilkan list presensi menunggu verifikasi dan pengajuan koreksi guru untuk proses moderasi admin.
    async function openFlagged(page = 1, correctionPage = 1) {
        try {
            const [result, correctionResult] = await Promise.all([
                api(`/api/v1/admin/flagged-attendances?page=${page}`),
                api(`/api/v1/admin/attendance-corrections?page=${correctionPage}`),
            ]);
            const items = Array.isArray(result.data) ? result.data : [];
            const corrections = Array.isArray(correctionResult.data) ? correctionResult.data : [];
            const currentPage = Number(result.current_page || page);
            const lastPage = Math.max(1, Number(result.last_page || 1));
            const total = Number(result.total || 0);
            const correctionCurrentPage = Number(correctionResult.current_page || correctionPage);
            const correctionLastPage = Math.max(1, Number(correctionResult.last_page || 1));
            const waitingStatuses = ['PENDING', 'FLAGGED'];

            if (!items.length && currentPage > lastPage) return openFlagged(lastPage, correctionCurrentPage);
            if (!corrections.length && correctionCurrentPage > correctionLastPage) return openFlagged(currentPage, correctionLastPage);

            let attendanceRowNumber = 0;
            const records = items.map((item) => {
                const sessions = ['masuk', 'pulang'].filter((session) => waitingStatuses.includes(item[`status_verifikasi_${session}`]));
                return sessions.map((session) => {
                    attendanceRowNumber += 1;
                    const label = session === 'masuk' ? 'Masuk' : 'Pulang';
                    const sessionBadgeClass = session === 'masuk' ? 'text-bg-primary' : 'text-bg-info';
                    const status = item[`status_verifikasi_${session}`];
                    const time = item[`jam_${session}`] || '—';
                    const noteId = `review-note-${item.id}-${session}`;
                    return `<tr>
                        <td><input class="form-check-input" type="checkbox" aria-label="Pilih presensi ${htmlSafe(item.user?.nama || '')} sesi ${label}" data-bulk-select data-attendance-id="${item.id}" data-attendance-session="${session}"></td>
                        <td>${attendanceRowNumber}</td>
                        <td>${htmlSafe(item.user?.nama || 'Nama tidak tersedia')}${item.user?.nip ? `<div class="small text-secondary">NIP ${htmlSafe(item.user.nip)}</div>` : ''}</td>
                        <td>${htmlSafe(item.tanggal || '—')}</td>
                        <td><span class="badge ${sessionBadgeClass}">${label}</span></td>
                        <td>${htmlSafe(time)}</td>
                        <td><span class="badge text-bg-warning">${htmlSafe(status)}</span></td>
                        <td>${item[`foto_${session}`] ? `<button class="btn btn-outline-primary btn-sm" type="button" data-attendance-photo="${item.id}" data-photo-session="${session}"><i class="bi bi-image"></i> Foto</button>` : '<span class="small text-secondary">Tidak tersedia</span>'}</td>
                        <td style="min-width:240px">
                            <label class="form-label small mb-1" for="${noteId}">Catatan admin (opsional)</label>
                            <textarea class="form-control form-control-sm mb-2" rows="2" id="${noteId}" placeholder="Tambahkan catatan bila diperlukan"></textarea>
                            <div class="d-flex flex-wrap gap-2">
                                <button class="btn btn-success btn-sm" data-review-id="${item.id}" data-review-session="${session}" data-decision="APPROVED">Setujui</button>
                                <button class="btn btn-outline-danger btn-sm" data-review-id="${item.id}" data-review-session="${session}" data-decision="REJECTED">Tolak</button>
                            </div>
                        </td>
                    </tr>`;
                }).join('');
            }).join('');
            const correctionRows = corrections.map((entry, index) => `<tr>
                <td>${index + 1}</td>
                <td>${htmlSafe(entry.user?.nama || 'Nama tidak tersedia')}</td>
                <td>${htmlSafe(entry.attendance?.tanggal || '—')}</td>
                <td>${htmlSafe(entry.session === 'masuk' ? 'Masuk' : entry.session === 'pulang' ? 'Pulang' : entry.session)}</td>
                <td>${htmlSafe(entry.attendance?.[`jam_${entry.session}`] || '—')}</td>
                <td style="min-width:200px">${htmlSafe(entry.reason || '—')}</td>
                <td>${entry.evidence_photo ? `<button class="btn btn-outline-primary btn-sm" type="button" data-correction-evidence="${entry.id}"><i class="bi bi-image"></i> Lihat bukti</button>` : '<span class="small text-secondary">Tidak ada bukti</span>'}</td>
                <td style="min-width:220px">
                    <label class="form-label small mb-1" for="correction-review-note-${entry.id}">Catatan admin (opsional)</label>
                    <textarea class="form-control form-control-sm mb-2" rows="2" id="correction-review-note-${entry.id}" placeholder="Catatan untuk guru"></textarea>
                    <div class="d-flex flex-wrap gap-2">
                        <button class="btn btn-success btn-sm" data-correction-review="${entry.id}" data-decision="APPROVED">Terima</button>
                        <button class="btn btn-outline-danger btn-sm" data-correction-review="${entry.id}" data-decision="REJECTED">Tolak</button>
                    </div>
                </td>
            </tr>`).join('');
            const attendancePagination = total > 0 ? `<nav class="d-flex justify-content-between align-items-center gap-2 mt-3" aria-label="Halaman moderasi presensi"><span class="small text-secondary">${total} record · Halaman ${currentPage} dari ${lastPage}</span><div class="btn-group btn-group-sm"><button class="btn btn-outline-secondary" type="button" data-page="${currentPage - 1}" ${currentPage <= 1 ? 'disabled' : ''}>Sebelumnya</button><button class="btn btn-outline-secondary" type="button" data-page="${currentPage + 1}" ${currentPage >= lastPage ? 'disabled' : ''}>Berikutnya</button></div></nav>` : '';
            const correctionPagination = Number(correctionResult.total || 0) > 0 ? `<nav class="d-flex justify-content-between align-items-center gap-2 mt-3" aria-label="Halaman pengajuan koreksi"><span class="small text-secondary">${correctionResult.total} pengajuan · Halaman ${correctionCurrentPage} dari ${correctionLastPage}</span><div class="btn-group btn-group-sm"><button class="btn btn-outline-secondary" type="button" data-correction-page="${correctionCurrentPage - 1}" ${correctionCurrentPage <= 1 ? 'disabled' : ''}>Sebelumnya</button><button class="btn btn-outline-secondary" type="button" data-correction-page="${correctionCurrentPage + 1}" ${correctionCurrentPage >= correctionLastPage ? 'disabled' : ''}>Berikutnya</button></div></nav>` : '';
            const modal = `<div class="modal fade" id="moderationPhotoModal" tabindex="-1" aria-labelledby="moderationPhotoTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content"><div class="modal-header"><h2 class="modal-title h5" id="moderationPhotoTitle">Foto bukti</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button></div><div class="modal-body text-center"><img id="moderationPhotoImage" class="img-fluid rounded" alt="Foto bukti presensi" style="max-height:75vh;object-fit:contain"><div id="moderationPhotoLoading" class="text-secondary py-5" hidden>Memuat foto...</div></div></div></div></div>`;

            setFeature('Moderasi Presensi', `<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3"><p class="small text-secondary mb-0">Tinjau presensi dan pengajuan koreksi guru.</p><button class="btn btn-outline-secondary btn-sm" type="button" data-refresh-moderation><i class="bi bi-arrow-clockwise"></i> Muat ulang</button></div>
                <div class="border rounded p-3 mb-3 bg-light">
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                        <strong>Moderasi massal</strong>
                        <span class="small text-secondary" data-bulk-count>0 sesi dipilih</span>
                    </div>
                    <div class="d-flex flex-wrap gap-2 align-items-start">
                        <textarea class="form-control form-control-sm" id="bulkModerationNote" rows="1" maxlength="2000" placeholder="Catatan admin untuk semua pilihan (opsional)" style="max-width:420px"></textarea>
                        <button class="btn btn-success btn-sm" type="button" data-bulk-decision="APPROVED" disabled>Setujui pilihan</button>
                        <button class="btn btn-outline-danger btn-sm" type="button" data-bulk-decision="REJECTED" disabled>Tolak pilihan</button>
                    </div>
                    <div class="small text-secondary mt-2">Pilih sesi presensi yang akan diproses. Keputusan massal hanya berlaku untuk sesi yang dipilih pada halaman ini.</div>
                </div>
                <h2 class="h5">Presensi menunggu verifikasi</h2>
                <div class="table-responsive"><table class="table table-bordered table-hover align-middle"><thead class="table-light"><tr><th><input class="form-check-input" type="checkbox" data-bulk-select-all aria-label="Pilih semua presensi pada halaman ini"></th><th>No.</th><th>Guru</th><th>Tanggal</th><th>Sesi</th><th>Waktu</th><th>Status</th><th>Bukti</th><th>Aksi</th></tr></thead><tbody>${items.length && records ? records : '<tr><td colspan="9" class="text-center text-secondary py-3">Tidak ada presensi baru yang menunggu.</td></tr>'}</tbody></table></div>${attendancePagination}
                <h2 class="h5 mt-4">Pengajuan koreksi dari guru</h2>
                <div class="table-responsive"><table class="table table-bordered table-hover align-middle"><thead class="table-light"><tr><th>No.</th><th>Guru</th><th>Tanggal</th><th>Sesi</th><th>Waktu Tercatat</th><th>Alasan</th><th>Bukti</th><th>Aksi</th></tr></thead><tbody>${corrections.length ? correctionRows : '<tr><td colspan="8" class="text-center text-secondary py-3">Tidak ada pengajuan koreksi yang menunggu.</td></tr>'}</tbody></table></div>${correctionPagination}${modal}`);

            const updateBulkControls = () => {
                const selectedCount = document.querySelectorAll('[data-bulk-select]:checked').length;
                const countLabel = document.querySelector('[data-bulk-count]');
                if (countLabel) countLabel.textContent = `${selectedCount} sesi dipilih`;
                document.querySelectorAll('[data-bulk-decision]').forEach((button) => { button.disabled = selectedCount === 0; });
            };
            document.querySelector('[data-bulk-select-all]')?.addEventListener('change', (event) => {
                document.querySelectorAll('[data-bulk-select]').forEach((checkbox) => { checkbox.checked = event.target.checked; });
                updateBulkControls();
            });
            document.querySelectorAll('[data-bulk-select]').forEach((checkbox) => checkbox.addEventListener('change', () => {
                const all = document.querySelectorAll('[data-bulk-select]');
                const checked = document.querySelectorAll('[data-bulk-select]:checked');
                const selectAll = document.querySelector('[data-bulk-select-all]');
                if (selectAll) selectAll.checked = all.length > 0 && all.length === checked.length;
                updateBulkControls();
            }));
            document.querySelectorAll('[data-bulk-decision]').forEach((button) => button.addEventListener('click', async () => {
                const selected = [...document.querySelectorAll('[data-bulk-select]:checked')].map((checkbox) => ({
                    id: Number(checkbox.dataset.attendanceId),
                    session: checkbox.dataset.attendanceSession,
                }));
                if (!selected.length) return;
                const decision = button.dataset.bulkDecision;
                const actionLabel = decision === 'APPROVED' ? 'menyetujui' : 'menolak';
                if (!window.confirm(`Yakin ${actionLabel} ${selected.length} sesi presensi sekaligus?`)) return;
                document.querySelectorAll('[data-bulk-decision]').forEach((control) => { control.disabled = true; });
                try {
                    const note = document.getElementById('bulkModerationNote')?.value.trim() || '';
                    const result = await api('/api/v1/admin/flagged-attendances/bulk-review', {
                        method: 'POST',
                        body: { items: selected, decision, note },
                    });
                    showToast(result.message || 'Moderasi massal berhasil.');
                    await openFlagged(currentPage, correctionCurrentPage);
                } catch (error) {
                    showToast(error.message || 'Moderasi massal gagal.');
                    updateBulkControls();
                }
            }));
            document.querySelector('[data-refresh-moderation]')?.addEventListener('click', () => openFlagged(currentPage, correctionCurrentPage));
            document.querySelectorAll('[data-page]').forEach((button) => button.addEventListener('click', () => openFlagged(Number(button.dataset.page), correctionCurrentPage)));
            document.querySelectorAll('[data-correction-page]').forEach((button) => button.addEventListener('click', () => openFlagged(currentPage, Number(button.dataset.correctionPage))));
            document.querySelectorAll('[data-review-id]').forEach((button) => button.addEventListener('click', async () => {
                const note = $(`review-note-${button.dataset.reviewId}-${button.dataset.reviewSession}`).value.trim();
                button.disabled = true;
                try {
                    await api(`/api/v1/admin/flagged-attendances/${button.dataset.reviewId}/review`, { method: 'POST', body: { session: button.dataset.reviewSession, decision: button.dataset.decision, note } });
                    await openFlagged(currentPage, correctionCurrentPage);
                } catch (error) { button.disabled = false; showToast(error.message); }
            }));
            document.querySelectorAll('[data-correction-review]').forEach((button) => button.addEventListener('click', async () => {
                button.disabled = true;
                try {
                    const note = $(`correction-review-note-${button.dataset.correctionReview}`).value.trim();
                    await api(`/api/v1/admin/attendance-corrections/${button.dataset.correctionReview}/review`, { method: 'POST', body: { decision: button.dataset.decision, note } });
                    await openFlagged(currentPage, correctionCurrentPage);
                } catch (error) { button.disabled = false; showToast(error.message); }
            }));
            document.querySelectorAll('[data-attendance-photo], [data-correction-evidence]').forEach((button) => button.addEventListener('click', async () => {
                const modalElement = document.getElementById('moderationPhotoModal');
                const image = document.getElementById('moderationPhotoImage');
                const loading = document.getElementById('moderationPhotoLoading');
                const modal = window.bootstrap?.Modal.getOrCreateInstance(modalElement);
                if (!modal) return showToast('Penampil foto tidak dapat dibuka. Muat ulang halaman.');
                image.hidden = true;
                loading.hidden = false;
                modal.show();
                button.disabled = true;
                try {
                    const path = button.dataset.attendancePhoto
                        ? `/api/v1/admin/flagged-attendances/${button.dataset.attendancePhoto}/photo/${button.dataset.photoSession}`
                        : `/api/v1/admin/attendance-corrections/${button.dataset.correctionEvidence}/evidence`;
                    const response = await fetch(window.aksaraApiUrl(path), { headers: { Authorization: `Bearer ${token}` } });
                    if (!response.ok) throw new Error('Foto bukti tidak dapat ditampilkan.');
                    if (photoUrl) URL.revokeObjectURL(photoUrl);
                    photoUrl = URL.createObjectURL(await response.blob());
                    image.src = photoUrl;
                    image.hidden = false;
                    loading.hidden = true;
                } catch (error) { modal.hide(); showToast(error.message); }
                finally { button.disabled = false; }
            }));
            document.getElementById('moderationPhotoModal')?.addEventListener('hidden.bs.modal', () => {
                if (photoUrl) URL.revokeObjectURL(photoUrl);
                photoUrl = null;
                document.getElementById('moderationPhotoImage')?.removeAttribute('src');
            }, { once: true });
        } catch (error) {
            setFeature('Moderasi Presensi', `<div class="alert alert-danger mb-0">${htmlSafe(error.message || 'Data moderasi gagal dimuat.')}</div>`);
        }
    }

    return { openFlagged };
};
