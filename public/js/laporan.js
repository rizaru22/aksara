(() => {
    let rendered = false;
    const token = localStorage.getItem('token') || sessionStorage.getItem('token');
    const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' })[char]);
    const holidayTypes = { NASIONAL: 'Libur nasional', CUTI_BERSAMA: 'Cuti bersama', SEKOLAH: 'Libur sekolah', MINGGU: 'Hari Minggu' };

    // Mengembalikan bulan aktif dalam format YYYY-MM untuk default filter laporan presensi guru.
    function currentMonth() {
        const now = new Date();
        return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;
    }

    // Menghitung total menit kerja dari data absensi masuk dan pulang yang tercatat pada satu bulan.
    function durationMinutes(items) {
        return items.reduce((total, item) => {
            if (!item.jam_masuk || !item.jam_pulang || item.status === 'LIBUR') return total;
            const [inHour, inMinute] = String(item.jam_masuk).split(':').map(Number);
            const [outHour, outMinute] = String(item.jam_pulang).split(':').map(Number);
            const start = inHour * 60 + inMinute;
            let end = outHour * 60 + outMinute;
            if (end < start) end += 24 * 60;
            return total + end - start;
        }, 0);
    }

    // Mengubah menit menjadi string yang lebih mudah dibaca, misalnya 6 jam 30 menit.
    function formatDuration(minutes) {
        return `${Math.floor(minutes / 60)} jam ${String(minutes % 60).padStart(2, '0')} menit`;
    }

    // Menyusun ringkasan total jam kerja bulanan beserta rekap mingguan untuk laporan user.
    function renderDurationSummary(items, year, monthNumber) {
        const monthStart = new Date(year, monthNumber - 1, 1);
        const monthEnd = new Date(year, monthNumber, 0);
        const weeks = [];
        let cursor = new Date(monthStart);
        while (cursor <= monthEnd) {
            const weekStart = new Date(cursor);
            const dayOfWeek = weekStart.getDay();
            weekStart.setDate(weekStart.getDate() - ((dayOfWeek + 6) % 7));
            const weekEnd = new Date(weekStart);
            weekEnd.setDate(weekEnd.getDate() + 6);
            const rangeStart = new Date(Math.max(weekStart.getTime(), monthStart.getTime()));
            const rangeEnd = new Date(Math.min(weekEnd.getTime(), monthEnd.getTime()));
            const inRange = items.filter((item) => {
                const date = new Date(`${item.tanggal}T12:00:00+07:00`);
                return date >= rangeStart && date <= rangeEnd;
            });
            const dateLabel = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', timeZone: 'Asia/Jakarta' });
            weeks.push(`<li class="d-flex justify-content-between align-items-center gap-2 py-2 border-bottom"><span class="small text-secondary">${dateLabel.format(rangeStart)}–${dateLabel.format(rangeEnd)}</span><strong class="small text-nowrap">${formatDuration(durationMinutes(inRange))}</strong></li>`);
            cursor = new Date(rangeEnd);
            cursor.setDate(cursor.getDate() + 1);
        }
        const completeDays = items.filter((item) => item.jam_masuk && item.jam_pulang && item.status !== 'LIBUR').length;
        return `<section class="row g-3 mb-3" aria-label="Rekap durasi presensi"><div class="col-sm-12"><article class="card"><div class="card-body"><h2 class="h5 mb-1">Total jam kerja</h2><p class="small text-secondary mb-3">Durasi dihitung dari jam masuk hingga jam pulang yang tercatat.</p><div class="row g-3"><div class="col-12 col-md-5"><div class="border rounded-3 p-3 h-100"><div class="small text-secondary">Total bulan ini</div><strong class="fs-4">${formatDuration(durationMinutes(items))}</strong><div class="small text-secondary">${completeDays} hari dengan presensi masuk dan pulang</div></div></div><div class="col-12 col-md-7"><div class="small text-secondary fw-semibold mb-1">Rekap mingguan</div><ul class="list-unstyled mb-0">${weeks.join('')}</ul></div></div></div></article></div></section>`;
    }

    // Mengambil data laporan presensi dari backend dan merender ringkasan serta detail per tanggal.
    async function loadAttendanceReport(month) {
        const target = document.getElementById('attendanceReportList');
        if (!target) return;
        const [year, monthNumber] = month.split('-').map(Number);
        const from = `${month}-01`;
        const lastDay = new Date(year, monthNumber, 0).getDate();
        const to = `${month}-${String(lastDay).padStart(2, '0')}`;
        target.innerHTML = '<div class="text-secondary small"><span class="spin"></span> Memuat laporan...</div>';

        try {
            const response = await fetch(window.aksaraApiUrl(`/api/v1/reports/my-attendance?from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}`), {
                headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
            });
            const result = await response.json().catch(() => ({}));
            if (!response.ok) throw new Error(result.message || 'Laporan presensi tidak dapat dimuat.');
            const items = result.data || [];
            const durationSummary = renderDurationSummary(items, year, monthNumber);
            const dateFormatter = new Intl.DateTimeFormat('id-ID', { day: '2-digit', month: 'short', year: 'numeric', timeZone: 'Asia/Jakarta' });
            const rows = items.map((item) => {
                const date = dateFormatter.format(new Date(`${item.tanggal}T12:00:00+07:00`));
                const attendanceDetail = item.status === 'NONAKTIF'
                    ? `Presensi tidak diwajibkan: ${item.detail || 'periode nonaktif sekolah'}`
                    : item.status === 'LIBUR'
                    ? item.jenis_libur === 'MINGGU'
                        ? 'Minggu'
                        : `${holidayTypes[item.jenis_libur] || 'Hari libur'}: ${item.detail}`
                    : item.detail;
                const checkoutDetail = item.alasan_pulang
                    ? `Alasan pulang di luar jadwal: ${item.alasan_pulang}`
                    : null;
                const detail = [attendanceDetail, checkoutDetail].filter(Boolean).join(' · ');
                const time = item.jam_masuk || item.jam_pulang
                    ? `${item.jam_masuk || '—'} / ${item.jam_pulang || '—'}`
                    : '—';
                return `<tr><td class="text-nowrap">${escapeHtml(date)}</td><td>${escapeHtml(detail || '—')}</td><td class="text-nowrap">${escapeHtml(time)}</td></tr>`;
            }).join('');
            target.innerHTML = `${durationSummary}<div class="table-responsive"><table class="table table-sm table-striped align-middle"><thead><tr><th>Tanggal</th><th>Keterangan</th><th>Masuk / Pulang</th></tr></thead><tbody>${rows || '<tr><td colspan="3" class="text-center text-secondary">Tidak ada data dalam periode ini.</td></tr>'}</tbody></table></div><p class="small text-secondary mb-0">Hari libur nasional, cuti bersama, dan libur sekolah dicantumkan pada kolom keterangan.</p>`;
        } catch (error) {
            target.innerHTML = `<div class="alert alert-warning mb-0">${escapeHtml(error.message)}</div>`;
        }
    }

    function renderAttendancePage(target){
        // HTML halaman Laporan Presensi akan dipindahkan ke sini.
        target.innerHTML = `
                <article class="card"><div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                        <div><h2 class="h5 mb-1">Laporan Presensi Harian</h2><p class="small text-secondary mb-0">Keterangan hari libur disertakan otomatis pada tanggal terkait.</p></div>
                            <form id="attendanceReportFilter" class="d-flex gap-2">
                                <label class="visually-hidden" for="attendanceReportMonth">Bulan laporan</label>
                                <input class="form-control" id="attendanceReportMonth" type="month" value="${currentMonth()}" required>
                                <button class="btn btn-outline-primary" type="submit">Tampilkan</button>
                            </form>
                        </div>
                        <div id="attendanceReportList" aria-live="polite"></div>
                    </div>
                </article>`;

        document.getElementById('attendanceReportFilter')?.addEventListener('submit', (event) => {
            event.preventDefault();
            loadAttendanceReport(document.getElementById('attendanceReportMonth').value);
        });

        loadAttendanceReport(document.getElementById('attendanceReportMonth').value);

    }

    
    function renderReportMenu(target){
        // Tampilan menu utama Laporan akan dibuat di sini.
        target.innerHTML = `
        <div class="row g-3">
            <div class="col-12 col-md-6">
                <button type="button"
                    class="card h-100 w-100 text-start border-0 shadow-sm"
                    id="openAttendanceReport">
                    <div class="card-body p-4">
                        <i class="bi bi-calendar-check fs-1 text-teal"></i>
                        <h2 class="h5 mt-3 mb-2">Laporan Presensi</h2>
                        <p class="text-secondary mb-0">
                            Lihat rekap presensi harian berdasarkan bulan.
                        </p>
                        <span class="d-inline-block mt-3 text-teal fw-semibold">
                            Lihat laporan
                            <i class="bi bi-arrow-right"></i>
                        </span>
                    </div>
                </button>
            </div>

            <div class="col-12 col-md-6">
                <button type="button"
                    class="card h-100 w-100 text-start border-0 shadow-sm"
                    id="openJournalReport">
                    <div class="card-body p-4">
                        <i class="bi bi-journal-text fs-1 text-teal"></i>
                        <h2 class="h5 mt-3 mb-2">Jurnal Mengajar</h2>
                        <p class="text-secondary mb-0">
                            Lihat riwayat jurnal dan jurnal yang masih berupa draf.
                        </p>
                        <span class="d-inline-block mt-3 text-teal fw-semibold">
                            Lihat jurnal
                            <i class="bi bi-arrow-right"></i>
                        </span>
                    </div>
                </button>
            </div>
        </div>
    `;

        document.getElementById('openAttendanceReport')
        ?.addEventListener('click',()=>{
            renderAttendancePage(target);

        });

        document.getElementById('openJournalReport')
        ?.addEventListener('click',()=>{
            openTeacherJournalHistory(target);

        });

    }

    window.addEventListener('aksara:page-changed', (event) => {
        if (event.detail?.page !== 'reports') return;
        const target = document.getElementById('reportsContent');
        if (!target) return;

        renderReportMenu(target);
      
    });
})();
