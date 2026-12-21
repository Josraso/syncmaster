/* SyncMaster Pro 2.0 — JS del panel. Sin scripts en línea (CSP de PS 8/9). @author josra */
(function () {
    'use strict';

    function base() {
        var r = document.getElementById('sm-root');
        return r ? r.getAttribute('data-sm-base') : '';
    }

    function esc(t) {
        var d = document.createElement('div');
        d.textContent = t == null ? '' : String(t);
        return d.innerHTML;
    }

    function getJson(url, cb) {
        var x = new XMLHttpRequest();
        x.open('GET', url + (url.indexOf('?') === -1 ? '?' : '&') + '_=' + Date.now(), true);
        x.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        x.onreadystatechange = function () {
            if (x.readyState !== 4) { return; }
            var data = null;
            try { data = JSON.parse(x.responseText); } catch (e) { data = null; }
            if (!data) {
                var txt = (x.responseText || '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().substring(0, 200);
                data = { success: false, error: 'Respuesta no válida del servidor (HTTP ' + x.status + ')' + (txt ? ': ' + txt : '') };
            }
            cb(data);
        };
        x.send();
    }

    function on(sel, fn) {
        var list = document.querySelectorAll(sel);
        for (var i = 0; i < list.length; i++) { fn(list[i]); }
    }

    document.addEventListener('DOMContentLoaded', function () {

        /* Confirmación en enlaces y botones */
        on('[data-sm-confirm]', function (el) {
            el.addEventListener('click', function (e) {
                if (!window.confirm(el.getAttribute('data-sm-confirm'))) {
                    e.preventDefault();
                    e.stopPropagation();
                }
            });
        });

        /* Copiar */
        on('[data-sm-copy]', function (btn) {
            btn.addEventListener('click', function () {
                var input = document.getElementById(btn.getAttribute('data-sm-copy'));
                if (!input) { return; }
                var done = function () {
                    var old = btn.innerHTML;
                    btn.innerHTML = '<i class="icon-ok"></i> Copiado';
                    setTimeout(function () { btn.innerHTML = old; }, 2000);
                };
                if (navigator.clipboard && navigator.clipboard.writeText && window.isSecureContext) {
                    navigator.clipboard.writeText(input.value).then(done, function () { input.select(); document.execCommand('copy'); done(); });
                } else {
                    input.select();
                    document.execCommand('copy');
                    done();
                }
            });
        });

        /* Procesar cola */
        on('[data-sm-run-queue]', function (btn) {
            btn.addEventListener('click', function () {
                var out = document.querySelector('[data-sm-run-queue-result]');
                btn.disabled = true;
                if (out) { out.innerHTML = '<i class="icon-refresh icon-spin"></i> Procesando…'; }
                getJson(base() + '&sm_ajax=runQueue', function (d) {
                    btn.disabled = false;
                    if (!out) { return; }
                    if (d.success) {
                        var s = d.stats || {};
                        out.innerHTML = '<span class="text-success">Enviados: ' + esc(s.processed || 0) + ', con error: ' + esc(s.failed || 0)
                            + '. Quedan ' + esc(d.queue ? d.queue.pending : 0) + ' pendientes.</span>';
                    } else {
                        out.innerHTML = '<span class="text-danger">' + esc(d.error) + '</span>';
                    }
                });
            });
        });

        /* Probar conexión */
        on('[data-sm-ping]', function (btn) {
            btn.addEventListener('click', function () {
                var id = btn.getAttribute('data-id');
                var out = document.querySelector('[data-sm-ping-result="' + id + '"]');
                btn.disabled = true;
                if (out) { out.innerHTML = '<i class="icon-refresh icon-spin"></i>'; }
                getJson(base() + '&sm_ajax=ping&id_connection=' + encodeURIComponent(id), function (d) {
                    btn.disabled = false;
                    if (!out) { return; }
                    out.innerHTML = d.success
                        ? '<span class="text-success"><i class="icon-check"></i> ' + esc(d.message || 'Conexión correcta') + '</span>'
                        : '<span class="text-danger"><i class="icon-remove"></i> ' + esc(d.error || 'Sin respuesta') + '</span>';
                });
            });
        });

        /* Carga inicial en directo: procesa lotes mientras la página está abierta */
        var rows = document.querySelectorAll('[data-sm-job-status="running"], [data-sm-job-status="pending"]');
        if (rows.length) {
            var row = rows[0];
            var idJob = row.getAttribute('data-sm-job');
            var live = document.querySelector('[data-sm-live]');
            var running = true;
            var labels = { pending: 'Pendiente', running: 'En marcha', paused: 'Pausada', done: 'Terminada', failed: 'Cancelada' };
            var phases = { categories: 'Categorías', manufacturers: 'Marcas', attributes: 'Atributos', features: 'Características',
                products: 'Productos', images: 'Imágenes', verification: 'Comprobación final' };

            var warn = function (e) {
                if (!running) { return undefined; }
                var msg = 'La carga sigue en marcha. Si sales, la continuará el cron (o vuelve a esta página).';
                e.returnValue = msg;
                return msg;
            };
            window.addEventListener('beforeunload', warn);
            // Los enlaces del propio panel (pausar, cancelar…) no deben avisar
            on('#sm-root a, [data-sm-job] a', function (a) { a.addEventListener('click', function () { running = false; }); });

            var paint = function (j) {
                if (!j) { return; }
                var bar = row.querySelector('[data-sm-job-bar]');
                if (bar) { bar.style.width = j.progress + '%'; bar.textContent = j.progress + '%'; }
                var ph = row.querySelector('[data-sm-job-phase]');
                if (ph) { ph.textContent = phases[j.phase] || j.phase; }
                var lb = row.querySelector('[data-sm-job-statuslabel]');
                if (lb) { lb.textContent = labels[j.status] || j.status; }
                var p = row.querySelector('[data-sm-job-processed]');
                if (p) { p.textContent = j.processed; }
                var f = row.querySelector('[data-sm-job-failed]');
                if (f) { f.textContent = j.failed; }
            };

            var finish = function (cls, html) {
                running = false;
                window.removeEventListener('beforeunload', warn);
                var bar = row.querySelector('[data-sm-job-bar]');
                if (bar) { bar.className = 'progress-bar'; }
                if (live) { live.className = 'alert ' + cls; live.innerHTML = html; live.style.display = ''; }
            };

            var step = function () {
                if (!running) { return; }
                getJson(base() + '&sm_ajax=nextBatch&id_job=' + encodeURIComponent(idJob), function (d) {
                    if (!running) { return; }
                    paint(d.job);
                    if (live) {
                        live.style.display = '';
                        live.className = 'alert alert-info';
                        live.innerHTML = '<i class="icon-refresh icon-spin"></i> ' + esc(d.message || ('Fase: ' + (d.job ? (phases[d.job.phase] || d.job.phase) : '')));
                    }
                    if (d.retry && live) {
                        live.className = 'alert alert-warning';
                        live.innerHTML = '<i class="icon-refresh icon-spin"></i> Fallo puntual, se reintenta el mismo lote: ' + esc(d.error);
                    }
                    if (d.done && d.error) {
                        finish('alert-danger', '<strong>Error:</strong> ' + esc(d.error));
                        return;
                    }
                    if (d.done) {
                        var failed = d.job ? d.job.failed : 0;
                        finish(failed ? 'alert-warning' : 'alert-success',
                            '<strong>Carga terminada.</strong> ' + esc(d.job ? d.job.processed : 0) + ' elementos enviados'
                            + (failed ? ', ' + esc(failed) + ' con error: revisa «Registros».' : ' sin errores.'));
                        return;
                    }
                    if (d.paused || (d.job && (d.job.status === 'paused' || d.job.status === 'failed'))) {
                        finish('alert-warning', 'Carga detenida' + (d.job && d.job.error ? ': ' + esc(d.job.error) : '.'));
                        return;
                    }
                    if (d.error && !d.retry && !d.busy) {
                        finish('alert-danger', '<strong>Error:</strong> ' + esc(d.error));
                        return;
                    }
                    // busy = el cron está con este lote; retry = fallo puntual
                    setTimeout(step, d.busy || d.retry ? 5000 : 300);
                });
            };
            step();
        }
    });
})();
