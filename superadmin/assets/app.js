(() => {
  const boot = window.__SA_BOOT__ || {};
  const state = {
    authenticated: !!boot.authenticated,
    csrfToken: boot.csrfToken || '',
    username: boot.username || '',
    totpEnabled: !!boot.totpEnabled,
    section: 'tenants',
    tenants: [],
    unlinked: [],
    system: null,
    summary: null,
    cachedAt: null,
    elapsedMs: null,
    filter: 'all',
    search: '',
    sortBy: 'domain',
    sortDir: 'asc',
    drawerDomain: null,
    drawerTab: 'overview',
    drawerDetail: null,
    currentLog: 'php',
    auditSubTab: 'audit',
    crmSubTab: 'monitor',
    crmData: null,
    extEditingId: null,
    qrInstance: null,
    qrPollTimer: null,
  };

  const $ = (id) => document.getElementById(id);

  function esc(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function toast(msg, type = 'ok') {
    const el = document.createElement('div');
    el.className = 'toast' + (type === 'err' ? ' err' : '');
    el.textContent = msg;
    $('toastStack').appendChild(el);
    setTimeout(() => el.remove(), 3800);
  }

  async function copyText(text, okMsg = 'Copiado al portapapeles') {
    const val = String(text ?? '');
    if (!val) return;
    try {
      if (navigator.clipboard && window.isSecureContext) {
        await navigator.clipboard.writeText(val);
      } else {
        const ta = document.createElement('textarea');
        ta.value = val;
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        document.execCommand('copy');
        ta.remove();
      }
      toast(okMsg);
    } catch (_) {
      toast('No se pudo copiar automáticamente; selecciona el texto.', 'err');
    }
  }

  function formatAgo(unixSec) {
    if (!unixSec) return 'sin caché';
    const diff = Math.max(0, Math.floor(Date.now() / 1000) - unixSec);
    if (diff < 60) return `hace ${diff}s`;
    if (diff < 3600) return `hace ${Math.floor(diff / 60)}m`;
    return `hace ${Math.floor(diff / 3600)}h`;
  }

  async function api(action, method = 'GET', body = null, query = null) {
    const headers = { Accept: 'application/json' };
    if (method === 'POST') {
      headers['Content-Type'] = 'application/json';
      headers['X-CSRF-Token'] = state.csrfToken || '';
    }
    const qs = new URLSearchParams({ action });
    if (query && typeof query === 'object') {
      Object.entries(query).forEach(([k, v]) => {
        if (v !== undefined && v !== null && v !== '') {
          qs.set(k, String(v));
        }
      });
    }
    const res = await fetch('api.php?' + qs.toString(), {
      method,
      headers,
      credentials: 'same-origin',
      body: body ? JSON.stringify(body) : undefined,
    });
    const data = await res.json().catch(() => ({}));
    if (res.status === 401 && action !== 'login') {
      showLogin();
      throw new Error(data.error || 'Sesión expirada');
    }
    if (!res.ok || data.error) {
      const err = new Error(data.error || `Error HTTP ${res.status}`);
      err.payload = data;
      throw err;
    }
    return data;
  }

  // Theme
  function applyTheme(theme) {
    document.documentElement.setAttribute('data-theme', theme);
    localStorage.setItem('ara_sa_theme', theme);
    const btn = $('btnToggleTheme');
    if (btn) btn.textContent = theme === 'dark' ? 'Tema claro' : 'Tema oscuro';
  }
  applyTheme(localStorage.getItem('ara_sa_theme') || 'light');

  function showLogin() {
    state.authenticated = false;
    $('loginView').classList.remove('hidden');
    $('appView').classList.add('hidden');
  }

  function showApp() {
    state.authenticated = true;
    $('loginView').classList.add('hidden');
    $('appView').classList.remove('hidden');
    $('sidebarUser').textContent = state.username || 'admin';
  }

  function switchSection(sec) {
    state.section = sec;
    document.querySelectorAll('.nav-item[data-sec]').forEach(el => {
      el.classList.toggle('active', el.dataset.sec === sec);
    });
    ['tenants', 'billing', 'crm', 'core', 'audit', 'security'].forEach(id => {
      $('sec-' + id).classList.toggle('hidden', id !== sec);
    });
    const titles = {
      tenants: 'Tiendas',
      billing: 'Facturación y Cobros',
      crm: 'CRM, Evolution API & Monitor',
      core: 'Núcleo y Releases',
      audit: 'Auditoría y Logs',
      security: 'Seguridad de Acceso',
    };
    $('topbarTitle').textContent = titles[sec] || 'Consola';
    $('sidebar').classList.remove('open');

    if (sec === 'billing') loadPayments();
    if (sec === 'crm') loadCrmOverview(false);
    if (sec === 'audit') loadAuditOrLogs();
    if (sec === 'security') renderSecuritySection();
  }

  async function loadDashboard(forceRefresh = false) {
    try {
      const data = await api('dashboard', 'GET', null, forceRefresh ? { refresh: '1' } : null);
      state.tenants   = data.tenants || [];
      state.system    = data.system || {};
      state.summary   = data.summary || {};
      state.cachedAt  = data.cached_at;
      state.elapsedMs = data.elapsed_ms;
      renderAll();
      if (state.drawerDomain) {
        renderDrawer();
      }
    } catch (e) {
      toast(e.message, 'err');
    }
  }

  async function loadUnlinked() {
    try {
      const data = await api('discover_unlinked');
      state.unlinked = data.sites || [];
      renderUnlinkedBar();
    } catch (_) {
      state.unlinked = [];
      renderUnlinkedBar();
    }
  }

  function renderAll() {
    const s = state.summary || {};
    const sys = state.system || {};

    const appVer = sys.currentAppVersion && sys.currentAppVersion !== 'N/A' ? `v${sys.currentAppVersion}` : 'N/A';
    $('navCountTenants').textContent = String(s.total ?? 0);
    if ($('sidebarAppVer')) $('sidebarAppVer').textContent = `ARA ${appVer}`;
    $('sidebarRelease').textContent  = sys.currentRelease || 'N/A';
    $('sidebarRam').textContent      = `${sys.memory?.percent ?? 0}%`;
    $('sidebarDisk').textContent     = `${sys.disk?.percent ?? 0}%`;
    $('syncMeta').textContent        = `${formatAgo(state.cachedAt)} · ${state.elapsedMs ?? 0}ms`;

    $('kpiStrip').innerHTML = `
      <div class="kpi-box">
        <div class="kpi-label">Tiendas en núcleo</div>
        <div class="kpi-val">${esc(s.total ?? 0)}</div>
        <div class="kpi-foot">${esc(s.active ?? 0)} activas · ${esc(s.suspended ?? 0)} suspendidas · ${esc(s.ordersToday ?? 0)} pedidos hoy</div>
      </div>
      <div class="kpi-box">
        <div class="kpi-label">Facturación mensual (MRR)</div>
        <div class="kpi-val">$${Number(s.mrr || 0).toFixed(2)}</div>
        <div class="kpi-foot">Cobrado este mes: $${Number(s.monthCollected || 0).toFixed(2)}</div>
      </div>
      <div class="kpi-box">
        <div class="kpi-label">Estado de cobros</div>
        <div class="kpi-val">${esc((s.overdue ?? 0) + (s.dueSoon ?? 0))}</div>
        <div class="kpi-foot">${esc(s.overdue ?? 0)} vencidas · ${esc(s.dueSoon ?? 0)} vencen en ≤ 7 días</div>
      </div>
      <div class="kpi-box">
        <div class="kpi-label">Núcleo ARA ${esc(appVer)} · BD v${esc(sys.schemaVersion ?? 14)}</div>
        <div class="kpi-val">${esc(sys.memory?.percent ?? 0)}% RAM · ${esc(sys.disk?.percent ?? 0)}% disco</div>
        <div class="kpi-foot">Uploads: ${esc(s.uploadsFormatted || '0 B')} · PHP ${esc(sys.phpVersion)}</div>
      </div>
    `;

    renderTenantsTable();
    renderCoreSection();
  }

  function renderUnlinkedBar() {
    const bar = $('unlinkedBar');
    if (!state.unlinked.length) {
      bar.classList.add('hidden');
      return;
    }
    bar.classList.remove('hidden');
    $('unlinkedCountText').textContent = `${state.unlinked.length} instalaciones ARA detectadas en CloudPanel fuera del núcleo compartido`;
    $('unlinkedBody').innerHTML = state.unlinked.map(u => `
      <tr>
        <td>
          <div class="cell-primary">${esc(u.domain)}</div>
          <div class="cell-sub mono">${esc(u.htdocs)}</div>
        </td>
        <td class="mono">${esc(u.site_user)}</td>
        <td class="num">${esc(u.uploads_formatted)}</td>
        <td>${u.has_config ? '<span class="status-tag status-ok"><span class="status-dot"></span>Config detectado</span>' : '<span class="status-tag status-warn">Sin config</span>'}</td>
        <td style="text-align:right;">
          <button class="btn btn-primary btn-sm" data-link-domain="${esc(u.domain)}">Vincular al núcleo</button>
        </td>
      </tr>
    `).join('');
  }

  function renderTenantsTable() {
    const q = state.search.trim().toLowerCase();
    let rows = (state.tenants || []).filter(t => {
      if (state.filter === 'active' && t.suspended) return false;
      if (state.filter === 'suspended' && !t.suspended) return false;
      if (state.filter === 'due' && (t.meta.days_until_due === null || t.meta.days_until_due > 7)) return false;
      if (!q) return true;
      return (t.domain || '').toLowerCase().includes(q)
        || (t.storeName || '').toLowerCase().includes(q)
        || (t.meta.owner_name || '').toLowerCase().includes(q)
        || (t.meta.plan || '').toLowerCase().includes(q);
    });

    const dir = state.sortDir === 'asc' ? 1 : -1;
    rows.sort((a, b) => {
      switch (state.sortBy) {
        case 'revenue': return (a.monthRevenue - b.monthRevenue) * dir;
        case 'uploads': return (a.uploadsBytes - b.uploadsBytes) * dir;
        case 'due': {
          const da = a.meta.days_until_due ?? 99999;
          const db = b.meta.days_until_due ?? 99999;
          return (da - db) * dir;
        }
        case 'orders': return (a.ordersTotal - b.ordersTotal) * dir;
        default: return a.domain.localeCompare(b.domain) * dir;
      }
    });

    if (!rows.length) {
      $('tenantsTableBody').innerHTML = '<tr><td colspan="7" style="text-align:center;padding:28px;color:var(--text-muted);">No hay tiendas que coincidan con el filtro.</td></tr>';
      return;
    }

    $('tenantsTableBody').innerHTML = rows.map(t => {
      const statusHtml = t.suspended
        ? '<span class="status-tag status-danger"><span class="status-dot"></span>Suspendida</span>'
        : (!t.dbOk
          ? '<span class="status-tag status-danger"><span class="status-dot"></span>Error BD</span>'
          : '<span class="status-tag status-ok"><span class="status-dot"></span>Activa</span>');

      let dueHtml = '<span class="cell-sub">Sin fecha de corte</span>';
      if (t.meta.next_billing_date) {
        const d = t.meta.days_until_due;
        if (d !== null && d < 0) {
          dueHtml = `<span class="status-tag status-danger">Vencida (${Math.abs(d)}d)</span>`;
        } else if (d !== null && d <= 7) {
          dueHtml = `<span class="status-tag status-warn">Vence en ${d}d</span>`;
        } else {
          dueHtml = `<span class="cell-sub num">Corte: ${esc(t.meta.next_billing_date)}</span>`;
        }
      }

      const sslDays = t.ssl?.days_left;
      let sslHtml = '<span class="cell-sub">—</span>';
      if (t.ssl?.exists && sslDays !== null && sslDays !== undefined) {
        const cls = sslDays <= 10 ? 'status-danger' : (sslDays <= 25 ? 'status-warn' : 'status-ok');
        sslHtml = `<span class="status-tag ${cls}">${esc(sslDays)}d</span>`;
      }

      const tierLabel = t.plugins?.planTier === 'single' ? '1 sede' : 'Multisede';
      const crm = t.crm || {};
      const crmTier = crm.crm_tier || 'off';
      const waBadge = crmTier !== 'off'
        ? (crm.evolution_status === 'open'
          ? '<span class="status-tag status-ok" style="font-size:10px;padding:1px 6px;">WA OK</span>'
          : '<span class="status-tag status-warn" style="font-size:10px;padding:1px 6px;">WA QR</span>')
        : '';
      const iaBadge = crmTier === 'ai'
        ? `<span class="status-tag status-info" style="font-size:10px;padding:1px 6px;">IA ${esc(crm.ai_monthly_msg_used ?? 0)}/${esc(crm.ai_monthly_msg_limit ?? 1500)} · $${Number(crm.ai_current_spend_usd || 0).toFixed(2)}</span>`
        : (crmTier === 'whatsapp'
          ? `<span class="status-tag" style="font-size:10px;padding:1px 6px;">WA Prueba: ${esc(crm.ai_trial_msgs_left ?? 50)}</span>`
          : '');
      const modSub = [tierLabel, t.plugins?.jewelry ? 'Joyería' : null, t.plugins?.credits ? 'Créditos' : null].filter(Boolean).join(' · ');

      return `
        <tr class="clickable" data-open-drawer="${esc(t.domain)}">
          <td>
            <div class="cell-primary">${esc(t.storeName)}</div>
            <div class="cell-sub mono">${esc(t.domain)}</div>
          </td>
          <td>
            <div>${statusHtml}</div>
            <div class="cell-sub num">Esquema v${esc(t.schemaVersion)}/${esc(t.targetSchemaVersion)}</div>
          </td>
          <td>
            <div class="num" style="font-weight:500;">${esc(t.meta.plan)} · $${Number(t.meta.monthly_price || 0).toFixed(2)}</div>
            <div style="margin-top:3px;">${dueHtml}</div>
          </td>
          <td class="num">
            <div>${esc(t.productsCount)} prod · ${esc(t.ordersTotal)} ped</div>
            <div class="cell-sub">Hoy: ${esc(t.ordersToday)} · Mes: $${Number(t.monthRevenue || 0).toFixed(2)}</div>
          </td>
          <td class="num">
            <div style="font-weight:500;">${esc(t.uploadsFormatted)}</div>
            <div class="cell-sub">${esc(modSub)}</div>
            ${(waBadge || iaBadge) ? `<div style="display:flex;gap:4px;flex-wrap:wrap;margin-top:3px;">${waBadge}${iaBadge}</div>` : ''}
          </td>
          <td class="num">${sslHtml}</td>
          <td style="text-align:right;" onclick="event.stopPropagation()">
            <button class="btn btn-sm" data-open-drawer="${esc(t.domain)}">Gestionar</button>
          </td>
        </tr>
      `;
    }).join('');
  }

  // Drawer
  async function openDrawer(domain) {
    state.drawerDomain = domain;
    state.drawerTab = 'overview';
    state.drawerDetail = null;
    $('drawerBackdrop').classList.remove('hidden');
    renderDrawer();
    try {
      const detail = await api('tenant_detail', 'GET', null, { domain });
      state.drawerDetail = detail;
      renderDrawer();
    } catch (e) {
      toast(e.message, 'err');
    }
  }

  function closeDrawer() {
    state.drawerDomain = null;
    $('drawerBackdrop').classList.add('hidden');
  }

  function renderDrawer() {
    const t = state.tenants.find(x => x.domain === state.drawerDomain);
    if (!t) return;

    $('drawerTitle').textContent = t.storeName || t.domain;
    $('drawerDomainSub').textContent = `${t.domain} · ${t.suspended ? 'Suspendida' : (t.dbOk ? 'Operativa' : 'Error BD')}`;

    document.querySelectorAll('.drawer-tab').forEach(b => {
      b.classList.toggle('active', b.dataset.dtab === state.drawerTab);
    });

    const body = $('drawerBody');

    if (state.drawerTab === 'overview') {
      body.innerHTML = `
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;">
          <button class="btn btn-primary btn-sm" id="dBtnSso">Entrar al Admin (SSO)</button>
          <a class="btn btn-sm" href="https://${esc(t.domain)}/" target="_blank" rel="noopener">Abrir tienda</a>
          <button class="btn btn-sm" id="dBtnHealth">Probar salud HTTP</button>
          <button class="btn btn-sm" id="dBtnRefreshOne">Refrescar métricas</button>
        </div>

        <div id="dHealthResult" class="hidden section-block mono" style="font-size:12px;"></div>

        <div class="stat-grid-mini">
          <div class="stat-mini"><div class="stat-mini-label">Productos</div><div class="stat-mini-val">${esc(t.productsCount)}</div></div>
          <div class="stat-mini"><div class="stat-mini-label">Pedidos (hoy / total)</div><div class="stat-mini-val">${esc(t.ordersToday)} / ${esc(t.ordersTotal)}</div></div>
          <div class="stat-mini"><div class="stat-mini-label">Ventas mes</div><div class="stat-mini-val">$${Number(t.monthRevenue || 0).toFixed(2)}</div></div>
          <div class="stat-mini"><div class="stat-mini-label">Clientes</div><div class="stat-mini-val">${esc(t.customersCount)}</div></div>
          <div class="stat-mini"><div class="stat-mini-label">Sedes / Push</div><div class="stat-mini-val">${esc(t.branchesCount)} / ${esc(t.pushSubscribers)}</div></div>
          <div class="stat-mini"><div class="stat-mini-label">Uploads en disco</div><div class="stat-mini-val">${esc(t.uploadsFormatted)}</div></div>
        </div>

        <div class="section-block">
          <h4>Estado técnico</h4>
          <div class="sys-mini" style="margin-bottom:6px;"><span>Conexión MySQL</span><strong>${t.dbOk ? 'OK' : esc(t.dbError || 'Error')}</strong></div>
          <div class="sys-mini" style="margin-bottom:6px;"><span>Esquema de BD</span><strong class="num">v${esc(t.schemaVersion)} / v${esc(t.targetSchemaVersion)}</strong></div>
          <div class="sys-mini" style="margin-bottom:6px;"><span>Módulos activos</span><strong>${esc([t.plugins?.planTier === 'single' ? '1 sede' : 'Multisede', t.plugins?.jewelry ? 'Joyería' : null, t.plugins?.credits ? 'Créditos/Fiados' : null, t.plugins?.crm ? (t.crm?.crm_tier === 'ai' ? 'CRM + IA' : 'CRM WhatsApp') : null].filter(Boolean).join(' · '))}</strong></div>
          <div class="sys-mini" style="margin-bottom:6px;"><span>Último pedido</span><strong class="num">${esc(t.lastOrderAt || 'Sin pedidos')}</strong></div>
          <div class="sys-mini" style="margin-bottom:6px;"><span>Certificado SSL</span><strong class="num">${t.ssl?.exists ? `${esc(t.ssl.valid_to)} (${esc(t.ssl.days_left)} días)` : 'No detectado'}</strong></div>
          <div class="sys-mini"><span>Métricas cacheadas</span><span class="num">${esc(formatAgo(t.cachedAt))}</span></div>
        </div>
      `;

      $('dBtnSso').onclick = async () => {
        try {
          const res = await api('impersonate_tenant', 'POST', { domain: t.domain });
          window.open(res.url, '_blank', 'noopener');
        } catch (e) { toast(e.message, 'err'); }
      };
      $('dBtnRefreshOne').onclick = async () => {
        try {
          await api('refresh_tenant', 'POST', { domain: t.domain });
          toast('Métricas actualizadas');
          await loadDashboard(false);
        } catch (e) { toast(e.message, 'err'); }
      };
      $('dBtnHealth').onclick = async () => {
        const box = $('dHealthResult');
        box.classList.remove('hidden');
        box.textContent = 'Probando endpoints en vivo...';
        try {
          const res = await api('check_health', 'POST', { domain: t.domain });
          const h = res.health;
          box.textContent = `GET / -> HTTP ${h.home.http_code} (${h.home.latency_ms}ms)\nGET /api.php?action=server_time -> HTTP ${h.api.http_code} (${h.api.latency_ms}ms)\nSSL -> ${h.ssl.exists ? h.ssl.valid_to + ' (' + h.ssl.days_left + 'd)' : 'sin cert'}\nVerificado: ${h.checked_at}`;
        } catch (e) {
          box.textContent = 'Error: ' + e.message;
        }
      };
      return;
    }

    if (state.drawerTab === 'billing') {
      const payments = state.drawerDetail?.payments || [];
      body.innerHTML = `
        <form id="dPayForm" class="section-block">
          <h4>Registrar cobro rápido</h4>
          <div class="form-grid-2">
            <div class="field"><label>Monto ($ USD)</label><input id="dPayAmount" class="input num" type="number" step="0.01" min="0" value="${esc(t.meta.monthly_price || 0)}" required></div>
            <div class="field"><label>Meses a extender</label><input id="dPayMonths" class="input num" type="number" min="1" max="36" value="1" required></div>
          </div>
          <div class="form-grid-2">
            <div class="field">
              <label>Método</label>
              <select id="dPayMethod" class="select">
                <option>Pago Móvil</option>
                <option>Zelle</option>
                <option>Binance</option>
                <option>Transferencia</option>
                <option>Efectivo</option>
              </select>
            </div>
            <div class="field"><label>Referencia</label><input id="dPayRef" class="input" type="text" placeholder="Opcional"></div>
          </div>
          <label style="display:flex;align-items:center;gap:8px;font-size:12px;margin-bottom:12px;">
            <input id="dPayReactivate" type="checkbox" checked> Reactivar tienda automáticamente si está suspendida
          </label>
          <button class="btn btn-primary btn-sm" type="submit">Registrar pago y extender vencimiento</button>
        </form>

        <form id="dMetaForm" class="section-block">
          <h4>Datos de suscripción y contacto</h4>
          <div class="form-grid-2">
            <div class="field">
              <label>Plan</label>
              <select id="dMetaPlan" class="select">
                <option ${t.meta.plan==='Básico'?'selected':''}>Básico</option>
                <option ${t.meta.plan==='Profesional'?'selected':''}>Profesional</option>
                <option ${t.meta.plan==='Empresarial'?'selected':''}>Empresarial</option>
                <option ${t.meta.plan==='Personalizado'?'selected':''}>Personalizado</option>
              </select>
            </div>
            <div class="field"><label>Mensualidad ($ USD)</label><input id="dMetaPrice" class="input num" type="number" step="0.01" min="0" value="${esc(t.meta.monthly_price || 0)}"></div>
          </div>
          <div class="form-grid-2">
            <div class="field"><label>Próxima fecha de corte</label><input id="dMetaDue" class="input num" type="date" value="${esc(t.meta.next_billing_date)}"></div>
            <div class="field"><label>Días de gracia</label><input id="dMetaGrace" class="input num" type="number" min="0" max="60" value="${esc(t.meta.grace_days ?? 5)}"></div>
          </div>
          <div class="form-grid-2">
            <div class="field"><label>Propietario / Contacto</label><input id="dMetaOwner" class="input" value="${esc(t.meta.owner_name)}"></div>
            <div class="field"><label>WhatsApp</label><input id="dMetaPhone" class="input" value="${esc(t.meta.owner_phone)}" placeholder="+58412..."></div>
          </div>
          <div class="field"><label>Notas internas</label><textarea id="dMetaNotes" class="textarea">${esc(t.meta.notes)}</textarea></div>
          <label style="display:flex;align-items:center;gap:8px;font-size:12px;margin-bottom:12px;">
            <input id="dMetaAutoSusp" type="checkbox" ${t.meta.auto_suspend ? 'checked' : ''}> Suspensión automática tras vencer los días de gracia
          </label>
          <button class="btn btn-sm" type="submit">Guardar ficha comercial</button>
        </form>

        <div class="section-block">
          <h4>Historial de pagos (${payments.length})</h4>
          ${payments.length ? `
            <div class="table-wrap">
              <table>
                <thead><tr><th>Fecha</th><th>Monto</th><th>Método / Ref</th><th>Corte</th></tr></thead>
                <tbody>
                  ${payments.map(p => `<tr><td class="num">${esc(p.paid_at)}</td><td class="num"><strong>$${Number(p.amount).toFixed(2)}</strong></td><td>${esc(p.method)} ${p.reference ? '· ' + esc(p.reference) : ''}</td><td class="num">${esc(p.next_due_after)}</td></tr>`).join('')}
                </tbody>
              </table>
            </div>
          ` : '<div class="cell-sub">Aún no hay pagos registrados para esta tienda.</div>'}
        </div>
      `;

      $('dPayForm').onsubmit = async (e) => {
        e.preventDefault();
        try {
          const res = await api('record_payment', 'POST', {
            domain: t.domain,
            amount: parseFloat($('dPayAmount').value || '0'),
            period_months: parseInt($('dPayMonths').value || '1', 10),
            method: $('dPayMethod').value,
            reference: $('dPayRef').value.trim(),
            auto_reactivate: $('dPayReactivate').checked,
          });
          toast(res.message);
          await loadDashboard(false);
          state.drawerDetail = await api('tenant_detail', 'GET', null, { domain: t.domain });
          renderDrawer();
        } catch (err) { toast(err.message, 'err'); }
      };

      $('dMetaForm').onsubmit = async (e) => {
        e.preventDefault();
        try {
          const res = await api('save_tenant', 'POST', {
            domain: t.domain,
            meta: {
              plan: $('dMetaPlan').value,
              monthly_price: parseFloat($('dMetaPrice').value || '0'),
              next_billing_date: $('dMetaDue').value,
              grace_days: parseInt($('dMetaGrace').value || '5', 10),
              owner_name: $('dMetaOwner').value,
              owner_phone: $('dMetaPhone').value,
              notes: $('dMetaNotes').value,
              auto_suspend: $('dMetaAutoSusp').checked,
            },
          });
          toast(res.message);
          await Promise.all([loadDashboard(false), loadCrmOverview(false)]);
          if (state.drawerDomain === t.domain) renderDrawer();
        } catch (err) { toast(err.message, 'err'); }
      };
      return;
    }

    if (state.drawerTab === 'modules') {
      const users = state.drawerDetail?.users || [];
      const crm = t.crm || {};
      const crmModOn = !!(t.plugins?.crm || (crm.crm_tier && crm.crm_tier !== 'off'));
      const crmModTier = crm.crm_tier === 'ai' ? 'ai' : 'whatsapp';
      body.innerHTML = `
        <form id="dModulesForm" class="section-block">
          <h4>Módulos y capacidades en base de datos</h4>
          <div class="switch-item">
            <div>
              <div style="font-weight:500;">Modo Multisede (planTier)</div>
              <div class="cell-sub">Habilita selector y transferencias entre múltiples sucursales.</div>
            </div>
            <input id="dModMulti" type="checkbox" ${t.plugins?.planTier !== 'single' ? 'checked' : ''}>
          </div>
          <div class="switch-item">
            <div>
              <div style="font-weight:500;">Plugin Joyería (venta por peso)</div>
              <div class="cell-sub">Activa precios por gramo/metal y configuración de tasas.</div>
            </div>
            <input id="dModJewelry" type="checkbox" ${t.plugins?.jewelry ? 'checked' : ''}>
          </div>
          <div class="switch-item">
            <div>
              <div style="font-weight:500;">Plugin Cuentas por Cobrar / Fiados VE</div>
              <div class="cell-sub">Libreta de clientes, abonos USD/Bs, Saldo a Favor y cobranza WhatsApp.</div>
            </div>
            <input id="dModCredits" type="checkbox" ${t.plugins?.credits ? 'checked' : ''}>
          </div>
          <div class="switch-item" style="align-items:flex-start;">
            <div style="flex:1;padding-right:10px;">
              <div style="font-weight:500;">Módulo CRM WhatsApp &amp; Agente IA</div>
              <div class="cell-sub">Activa o desactiva la bandeja WhatsApp, presupuestos PNG, campañas y piloto IA dentro de ARA.</div>
              <div id="dModCrmTierWrap" style="margin-top:8px;${crmModOn ? '' : 'display:none;'}">
                <select id="dModCrmTier" class="select" style="max-width:280px;font-size:12px;padding:5px 8px;">
                  <option value="whatsapp" ${crmModTier === 'whatsapp' ? 'selected' : ''}>CRM WhatsApp (Gratis en Base)</option>
                  <option value="ai" ${crmModTier === 'ai' ? 'selected' : ''}>Piloto Automático IA (+\$20/mes)</option>
                </select>
              </div>
            </div>
            <input id="dModCrm" type="checkbox" ${crmModOn ? 'checked' : ''}>
          </div>
          <div style="margin-top:12px;">
            <button class="btn btn-primary btn-sm" type="submit">Aplicar módulos</button>
          </div>
        </form>

        <div class="section-block">
          <h4>Usuarios staff de la tienda (${users.length})</h4>
          ${users.length ? `
            <div class="table-wrap" style="margin-bottom:14px;">
              <table>
                <thead><tr><th>Usuario</th><th>Nombre</th><th>Rol</th><th>Estado</th></tr></thead>
                <tbody>
                  ${users.map(u => `<tr><td class="mono">${esc(u.username)}</td><td>${esc(u.name)}</td><td>${esc(u.role)}</td><td>${u.active ? 'Activo' : 'Inactivo'}</td></tr>`).join('')}
                </tbody>
              </table>
            </div>
          ` : '<div class="cell-sub" style="margin-bottom:12px;">No se encontraron usuarios en settings.users (o usa admin legacy).</div>'}

          <form id="dResetStaffForm">
            <div class="form-grid-2">
              <div class="field"><label>Usuario a restablecer</label><input id="dStaffUser" class="input mono" value="admin" required></div>
              <div class="field"><label>Nueva contraseña (mín. 6)</label><input id="dStaffPass" class="input" type="password" minlength="6" required></div>
            </div>
            <button class="btn btn-sm" type="submit">Restablecer contraseña</button>
          </form>
        </div>
      `;

      $('dModCrm').onchange = () => {
        $('dModCrmTierWrap').style.display = $('dModCrm').checked ? '' : 'none';
      };

      $('dModulesForm').onsubmit = async (e) => {
        e.preventDefault();
        try {
          const res = await api('save_tenant', 'POST', {
            domain: t.domain,
            plugins: {
              planTier: $('dModMulti').checked ? 'multi' : 'single',
              jewelry: $('dModJewelry').checked,
              credits: $('dModCredits').checked,
              crm: $('dModCrm').checked,
              crmTier: $('dModCrmTier').value,
            },
          });
          toast(res.message);
          await Promise.all([loadDashboard(false), loadCrmOverview(false)]);
          if (state.drawerDomain === t.domain) renderDrawer();
        } catch (err) { toast(err.message, 'err'); }
      };

      $('dResetStaffForm').onsubmit = async (e) => {
        e.preventDefault();
        try {
          const res = await api('reset_store_admin', 'POST', {
            domain: t.domain,
            username: $('dStaffUser').value.trim(),
            new_password: $('dStaffPass').value,
          });
          $('dStaffPass').value = '';
          toast(res.message);
        } catch (err) { toast(err.message, 'err'); }
      };
      return;
    }

    if (state.drawerTab === 'crm') {
      if (!state.crmData) {
        loadCrmOverview(false).then(() => { if (state.drawerDomain === t.domain && state.drawerTab === 'crm') renderDrawer(); });
      }
      const crm = t.crm || {};
      const proxies = state.crmData?.proxies || [];
      const evoInstances = state.crmData?.evolution?.instances || [];
      const instName = crm.evolution_instance || ('ara_' + t.domain.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 48));
      const liveInst = evoInstances.find(x => x.instanceName === (crm.evolution_instance || instName));
      const liveBadge = liveInst
        ? (liveInst.status === 'open'
          ? `<span class="status-tag status-ok"><span class="status-dot"></span>Conectado (${esc(liveInst.phone || 'WA')})</span>`
          : `<span class="status-tag status-warn"><span class="status-dot"></span>${esc(liveInst.status || 'Desconectado')}</span>`)
        : '<span class="status-tag">Sin instancia en Contabo</span>';

      body.innerHTML = `
        <div class="section-block">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:10px;">
            <h4 style="margin:0;">Estado en Evolution API (Contabo)</h4>
            ${liveBadge}
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button class="btn btn-primary btn-sm" id="dCrmBtnProvision">${liveInst ? 'Re-aprovisionar / Sync' : 'Crear instancia en 1 clic'}</button>
            ${liveInst ? `
              <button class="btn btn-sm" id="dCrmBtnQr">Ver / Escanear QR</button>
              <button class="btn btn-sm" id="dCrmBtnRestart">Reiniciar</button>
              <button class="btn btn-danger btn-sm" id="dCrmBtnLogout">Desconectar</button>
            ` : ''}
          </div>
        </div>

        <form id="dCrmForm" class="section-block">
          <h4>Plan CRM, Motor y Límites</h4>
          <div class="form-grid-2">
            <div class="field">
              <label>Nivel del Plugin CRM</label>
              <select id="dCrmTier" class="select">
                <option value="off" ${crm.crm_tier==='off'?'selected':''}>Sin CRM (Clásico)</option>
                <option value="whatsapp" ${crm.crm_tier==='whatsapp'?'selected':''}>CRM WhatsApp (Gratis en Base)</option>
                <option value="ai" ${crm.crm_tier==='ai'?'selected':''}>Piloto Automático IA (+\$20/mes)</option>
              </select>
            </div>
            <div class="field">
              <label>Motor WhatsApp</label>
              <select id="dCrmEngine" class="select">
                <option value="baileys" ${crm.wa_engine!=='cloud_api'?'selected':''}>Baileys (QR en Contabo)</option>
                <option value="cloud_api" ${crm.wa_engine==='cloud_api'?'selected':''}>WhatsApp Cloud API (Meta)</option>
              </select>
            </div>
          </div>

          <div class="form-grid-2">
            <div class="field">
              <label>Nombre de instancia Evolution</label>
              <input id="dCrmInstance" class="input mono" value="${esc(crm.evolution_instance || instName)}" placeholder="ara_mitienda">
            </div>
            <div class="field">
              <label>Proxy ISP Estático</label>
              <select id="dCrmProxy" class="select">
                <option value="0">Directo IP de Contabo (sin proxy)</option>
                ${proxies.map(p => `<option value="${esc(p.id)}" ${Number(crm.proxy_id)===Number(p.id)?'selected':''}>${esc(p.label)} (${esc(p.protocol)} · ${esc(p.assigned_cnt)} tiendas)</option>`).join('')}
              </select>
            </div>
          </div>

          <div class="form-grid-2">
            <div class="field"><label>Barra mensajes IA / mes</label><input id="dCrmMsgLim" class="input num" type="number" min="0" value="${esc(crm.ai_monthly_msg_limit ?? 1500)}"></div>
            <div class="field"><label>Candado OpenRouter ($ USD/mes)</label><input id="dCrmUsdLim" class="input num" type="number" step="0.1" min="0" value="${esc(crm.ai_monthly_limit_usd ?? 3)}"></div>
          </div>

          <div class="form-grid-2" style="align-items:end;">
            <label style="display:flex;align-items:center;gap:8px;font-size:12px;padding-bottom:10px;">
              <input id="dCrmCampOn" type="checkbox" ${crm.campaigns_enabled ? 'checked' : ''}> Habilitar Campañas WhatsApp
            </label>
            <div class="field"><label>Tope campañas / día</label><input id="dCrmCampLim" class="input num" type="number" min="0" max="5000" value="${esc(crm.campaign_daily_limit ?? 100)}"></div>
          </div>

          <label style="display:flex;align-items:center;gap:8px;font-size:12px;margin-bottom:12px;">
            <input id="dCrmApplyProxy" type="checkbox" ${liveInst ? 'checked' : ''}> Aplicar proxy seleccionado inmediatamente en Evolution API
          </label>
          <button class="btn btn-primary btn-sm" type="submit">Guardar configuración CRM</button>
        </form>

        <div class="section-block">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:8px;">
            <h4 style="margin:0;">Consumo IA, Recargas y Control Rápido</h4>
            <span class="mono cell-sub">${esc(crm.ai_monthly_msg_used ?? 0)}/${esc(crm.ai_monthly_msg_limit ?? 1500)} msgs · $${Number(crm.ai_current_spend_usd || 0).toFixed(2)}/${Number(crm.ai_monthly_limit_usd || 3).toFixed(2)} USD · Prueba: ${esc(crm.ai_trial_msgs_left ?? 50)}</span>
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;">
            <button class="btn btn-sm" id="dCrmBtnGrantTrial" type="button">+50 msgs prueba</button>
            <button class="btn btn-sm" id="dCrmBtnTopup" type="button">Recargar +1,500 msgs</button>
            <button class="btn btn-danger btn-sm" id="dCrmBtnEmergencyPause" type="button">Pausa emergencia IA</button>
          </div>
          <div style="border-top:1px solid var(--border);padding-top:10px;">
            <label style="display:block;font-size:11.5px;font-weight:600;margin-bottom:6px;">QA Bot (Probar agente IA con el catálogo de ${esc(t.domain)})</label>
            <div style="display:flex;gap:6px;">
              <input id="dCrmQaInput" class="input" placeholder="Ej: ¿Tienen disponible ... y cuánto cuesta?" style="flex:1;">
              <button class="btn btn-sm" id="dCrmBtnQaRun" type="button">Probar QA</button>
            </div>
            <pre id="dCrmQaOut" class="console hidden" style="margin-top:8px;max-height:160px;"></pre>
          </div>
        </div>
      `;

      const readDrawerCrmPayload = (forceActiveTier = false) => {
        const tier = $('dCrmTier').value;
        return {
          domain: t.domain,
          crm_tier: forceActiveTier && tier === 'off' ? 'whatsapp' : tier,
          wa_engine: $('dCrmEngine').value,
          evolution_instance: $('dCrmInstance').value.trim(),
          proxy_id: parseInt($('dCrmProxy').value || '0', 10),
          ai_monthly_msg_limit: parseInt($('dCrmMsgLim').value || '1500', 10),
          ai_monthly_limit_usd: parseFloat($('dCrmUsdLim').value || '3'),
          campaigns_enabled: $('dCrmCampOn').checked,
          campaign_daily_limit: parseInt($('dCrmCampLim').value || '100', 10),
          apply_proxy: !!$('dCrmApplyProxy')?.checked,
        };
      };

      $('dCrmBtnProvision').onclick = async () => {
        const btn = $('dCrmBtnProvision');
        btn.disabled = true;
        try {
          const payload = readDrawerCrmPayload(true);
          const res = await api('crm_provision_tenant', 'POST', payload);
          toast(res.message);
          if (res.result?.proxy_warning) toast(res.result.proxy_warning, 'err');
          await Promise.all([loadDashboard(false), loadCrmOverview(false)]);
          openQrModal(res.result?.crm?.evolution_instance || payload.evolution_instance);
        } catch (err) { toast(err.message, 'err'); }
        finally { btn.disabled = false; }
      };

      if (liveInst) {
        $('dCrmBtnQr').onclick = () => openQrModal(liveInst.instanceName);
        $('dCrmBtnRestart').onclick = async () => {
          try {
            const res = await api('crm_restart_instance', 'POST', { instanceName: liveInst.instanceName });
            toast(res.message);
            await loadCrmOverview(false);
            renderDrawer();
          } catch (err) { toast(err.message, 'err'); }
        };
        $('dCrmBtnLogout').onclick = async () => {
          if (!confirm(`¿Desconectar sesión WhatsApp de ${liveInst.instanceName}?`)) return;
          try {
            const res = await api('crm_logout_instance', 'POST', { instanceName: liveInst.instanceName });
            toast(res.message);
            await loadCrmOverview(false);
            renderDrawer();
          } catch (err) { toast(err.message, 'err'); }
        };
      }

      $('dCrmForm').onsubmit = async (e) => {
        e.preventDefault();
        try {
          const res = await api('crm_save_tenant', 'POST', readDrawerCrmPayload(false));
          toast(res.message);
          if (res.result?.proxy_warning) toast(res.result.proxy_warning, 'err');
          await Promise.all([loadDashboard(false), loadCrmOverview(false)]);
        } catch (err) { toast(err.message, 'err'); }
      };

      $('dCrmBtnGrantTrial').onclick = async () => {
        try {
          const res = await api('crm_grant_trial', 'POST', { domain: t.domain, count: 50 });
          toast(res.message);
          await Promise.all([loadDashboard(false), loadCrmOverview(false)]);
          renderDrawer();
        } catch (err) { toast(err.message, 'err'); }
      };

      $('dCrmBtnTopup').onclick = async () => {
        if (!confirm(`¿Sumar +1,500 mensajes IA mensuales a ${t.domain}?`)) return;
        try {
          const res = await api('crm_topup_msgs', 'POST', { domain: t.domain, count: 1500 });
          toast(res.message);
          await Promise.all([loadDashboard(false), loadCrmOverview(false)]);
          renderDrawer();
        } catch (err) { toast(err.message, 'err'); }
      };

      $('dCrmBtnEmergencyPause').onclick = async () => {
        if (!confirm(`¿Pausar de emergencia la IA, sub-key OpenRouter y campañas de ${t.domain}? (El QR seguirá vinculado)`)) return;
        try {
          const res = await api('crm_emergency_pause', 'POST', { domain: t.domain });
          toast(res.message);
          await Promise.all([loadDashboard(false), loadCrmOverview(false)]);
          renderDrawer();
        } catch (err) { toast(err.message, 'err'); }
      };

      $('dCrmBtnQaRun').onclick = async () => {
        const msg = ($('dCrmQaInput')?.value || '').trim();
        if (!msg) return toast('Escribe un mensaje para probar.', 'err');
        const btn = $('dCrmBtnQaRun');
        const out = $('dCrmQaOut');
        btn.disabled = true;
        out.classList.remove('hidden');
        out.textContent = 'Consultando agente IA de la tienda...';
        try {
          const res = await api('crm_qa_bot', 'POST', { domain: t.domain, message: msg });
          const toolsNames = (res.qa?.tools_used || []).map(x => x.name).join(', ') || 'ninguna';
          out.textContent = `Respuesta:\n${res.qa?.reply || ''}\n\n[Tools: ${toolsNames} · Tokens: ${(res.qa?.tokens_in || 0) + (res.qa?.tokens_out || 0)} · Costo: $${Number(res.qa?.cost_usd || 0).toFixed(5)}]`;
        } catch (err) {
          out.textContent = 'Error: ' + err.message;
        } finally {
          btn.disabled = false;
        }
      };
      return;
    }

    if (state.drawerTab === 'ops') {
      const willSuspend = !t.suspended;
      body.innerHTML = `
        <div class="section-block">
          <h4>Mantenimiento y respaldo</h4>
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <a class="btn btn-sm" href="api.php?action=download_backup&domain=${encodeURIComponent(t.domain)}">Descargar Backup SQL (.sql.gz)</a>
            <button class="btn btn-sm" id="dBtnMigrateOne">Migrar esquema BD</button>
            <button class="btn btn-sm" id="dBtnClearCache">Limpiar caché SEO / Sitemap</button>
          </div>
        </div>

        <form id="dSuspendForm" class="section-block">
          <h4>${willSuspend ? 'Suspender tienda' : 'Reactivar tienda'}</h4>
          <p class="cell-sub" style="margin:0 0 10px;">
            ${willSuspend
              ? 'Al suspenderla, el catálogo y el /admin de esta tienda mostrarán el aviso de suspensión (HTTP 402).'
              : 'Al reactivarla se elimina el bloqueo inmediatamente y vuelve a operar normalmente.'}
          </p>
          ${willSuspend ? `
            <div class="field"><label>Mensaje visible para el cliente</label><textarea id="dSuspReason" class="textarea">${esc(t.suspendReason || 'Esta tienda se encuentra temporalmente suspendida por facturación o mantenimiento.')}</textarea></div>
            <div class="field"><label>WhatsApp o enlace de contacto (opcional)</label><input id="dSuspContact" class="input" value="${esc(t.suspendContact || t.meta.owner_phone || '')}"></div>
          ` : ''}
          <button class="btn btn-sm ${willSuspend ? 'btn-danger' : 'btn-ok'}" type="submit">
            ${willSuspend ? 'Confirmar suspensión' : 'Reactivar tienda ahora'}
          </button>
        </form>
      `;

      $('dBtnMigrateOne').onclick = async () => {
        try {
          const res = await api('migrate_tenant', 'POST', { domain: t.domain });
          toast(res.message);
          await loadDashboard(false);
        } catch (e) { toast(e.message, 'err'); }
      };
      $('dBtnClearCache').onclick = async () => {
        try {
          const res = await api('clear_cache', 'POST', { domain: t.domain });
          toast(res.message);
        } catch (e) { toast(e.message, 'err'); }
      };
      $('dSuspendForm').onsubmit = async (e) => {
        e.preventDefault();
        try {
          const res = await api('toggle_suspend', 'POST', {
            domain: t.domain,
            suspended: willSuspend,
            reason: $('dSuspReason') ? $('dSuspReason').value : '',
            contact: $('dSuspContact') ? $('dSuspContact').value : '',
          });
          toast(res.message);
          await Promise.all([loadDashboard(false), loadCrmOverview(false)]);
          if (state.drawerDomain === t.domain) renderDrawer();
        } catch (err) { toast(err.message, 'err'); }
      };
    }
  }

  // Billing section
  async function loadPayments() {
    try {
      const data = await api('payments');
      const list = data.payments || [];
      $('billingMonthTotal').textContent = `$${Number(data.monthCollected || 0).toFixed(2)}`;
      $('billingMrrTotal').textContent   = `$${Number(state.summary?.mrr || 0).toFixed(2)}`;
      $('paymentsBody').innerHTML = list.length ? list.map(p => `
        <tr>
          <td class="num">${esc(p.paid_at)}</td>
          <td class="mono">${esc(p.domain)}</td>
          <td class="num"><strong>$${Number(p.amount).toFixed(2)}</strong></td>
          <td>${esc(p.method)}</td>
          <td class="mono">${esc(p.reference || '—')}</td>
          <td class="num">+${esc(p.period_months)} mes(es) -> ${esc(p.next_due_after)}</td>
          <td>${esc(p.actor)}</td>
        </tr>
      `).join('') : '<tr><td colspan="7" style="text-align:center;padding:24px;color:var(--text-muted);">Sin pagos registrados todavía.</td></tr>';
    } catch (e) {
      toast(e.message, 'err');
    }
  }

  // Core & Releases
  function renderCoreSection() {
    const sys = state.system || {};
    const rels = sys.releases || [];
    const cur = sys.currentMeta || rels.find(r => r.isCurrent) || null;
    const appVer = sys.currentAppVersion && sys.currentAppVersion !== 'N/A' ? `v${sys.currentAppVersion}` : 'N/A';

    if ($('coreKpiStrip')) {
      $('coreKpiStrip').innerHTML = `
        <div class="kpi-box">
          <div class="kpi-label">Versión en Producción</div>
          <div class="kpi-val">ARA ${esc(appVer)}</div>
          <div class="kpi-foot">${esc(cur?.summary || 'Núcleo compartido activo')}</div>
        </div>
        <div class="kpi-box">
          <div class="kpi-label">Release Activa</div>
          <div class="kpi-val mono" style="font-size:16px;">${esc(sys.currentRelease || 'N/A')}</div>
          <div class="kpi-foot">${esc(cur?.mtime || '—')} · ${esc(cur?.sizeFormatted || '—')}${cur?.gitCommit ? ' · commit ' + esc(cur.gitCommit) : ''}</div>
        </div>
        <div class="kpi-box">
          <div class="kpi-label">Esquema BD & Runtime</div>
          <div class="kpi-val">Esquema v${esc(sys.schemaVersion ?? 14)}</div>
          <div class="kpi-foot">PHP ${esc(sys.phpVersion || '')} · ${esc(cur?.bundle || '—')}</div>
        </div>
        <div class="kpi-box">
          <div class="kpi-label">Releases Guardadas</div>
          <div class="kpi-val">${esc(rels.length)}</div>
          <div class="kpi-foot">Disco VPS: ${esc(sys.disk?.used || '—')} / ${esc(sys.disk?.total || '—')}</div>
        </div>
      `;
    }

    $('releasesBody').innerHTML = rels.length ? rels.map(r => {
      const verLabel = r.appVersion && r.appVersion !== 'desconocida' ? `v${r.appVersion}` : 'Sin etiqueta';
      return `
      <tr>
        <td>
          <div class="mono cell-primary">${esc(r.id)}</div>
          ${r.gitCommit ? `<div class="cell-sub mono">commit: ${esc(r.gitCommit)}</div>` : ''}
        </td>
        <td>
          <div><span class="status-tag ${r.isCurrent ? 'status-ok' : 'status-info'}">${esc(verLabel)}</span></div>
          <div class="cell-sub num">Esquema v${esc(r.schemaVersion ?? 14)}</div>
        </td>
        <td style="max-width:340px;">
          <div style="font-weight:500;">${esc(r.summary || '—')}</div>
          <div class="cell-sub mono">${esc(r.bundle || '—')}${r.sizeFormatted ? ' · ' + esc(r.sizeFormatted) : ''}</div>
        </td>
        <td class="num">${esc(r.mtime)}</td>
        <td>${r.isCurrent ? '<span class="status-tag status-ok"><span class="status-dot"></span>Activa</span>' : '<span class="status-tag">Respaldo</span>'}</td>
        <td style="text-align:right;">
          ${r.isCurrent ? '<span class="cell-sub">En producción</span>' : `<button class="btn btn-sm" data-rollback="${esc(r.id)}">Activar / Rollback</button>`}
        </td>
      </tr>
    `;
    }).join('') : '<tr><td colspan="6" class="cell-sub">Sin releases.</td></tr>';
  }

  // Audit & Logs
  async function loadAuditOrLogs() {
    const sub = state.auditSubTab;
    $('auditTableWrap').classList.toggle('hidden', sub !== 'audit');
    $('logConsoleWrap').classList.toggle('hidden', sub === 'audit');

    if (sub === 'audit') {
      try {
        const data = await api('audit');
        const rows = data.entries || [];
        $('auditBody').innerHTML = rows.length ? rows.map(a => `
          <tr>
            <td class="num">${esc(a.created_at)}</td>
            <td>${esc(a.actor)}</td>
            <td class="mono">${esc(a.action)}</td>
            <td class="mono">${esc(a.target || '—')}</td>
            <td>${esc(a.details || '—')}</td>
            <td class="mono">${esc(a.ip)}</td>
          </tr>
        `).join('') : '<tr><td colspan="6" style="text-align:center;padding:24px;color:var(--text-muted);">Sin registros de auditoría.</td></tr>';
      } catch (e) { toast(e.message, 'err'); }
    } else {
      $('logViewer').textContent = 'Cargando...';
      try {
        const data = await api('logs', 'GET', null, { type: sub });
        $('logViewer').textContent = data.content || 'Sin contenido.';
      } catch (e) { $('logViewer').textContent = 'Error: ' + e.message; }
    }
  }

  // Security & 2FA
  function renderSecuritySection() {
    $('totpStatusText').innerHTML = state.totpEnabled
      ? '<span class="status-tag status-ok"><span class="status-dot"></span>2FA TOTP activado</span>'
      : '<span class="status-tag status-warn">2FA desactivado</span>';
    $('totpEnableBlock').classList.toggle('hidden', state.totpEnabled);
    $('totpDisableBlock').classList.toggle('hidden', !state.totpEnabled);
  }

  // CRM, Evolution API, Proxies ISP & Monitor 24/7
  async function loadCrmOverview(withOpenRouter = false) {
    try {
      const data = await api('crm_overview', 'GET', null, withOpenRouter ? { with_or: '1' } : null);
      state.crmData = data;
      if (state.section === 'crm') {
        renderCrmSection();
      }
      if (state.drawerDomain && state.drawerTab === 'crm') {
        renderDrawer();
      }
    } catch (e) {
      if (state.section === 'crm' && $('crmPanelBody')) {
        $('crmPanelBody').innerHTML = `<div class="alert-box">${esc(e.message)}</div>`;
      }
    }
  }

  function stopQrPolling() {
    if (state.qrPollTimer) {
      clearInterval(state.qrPollTimer);
      state.qrPollTimer = null;
    }
  }

  function closeQrModal() {
    stopQrPolling();
    $('crmQrModal').classList.add('hidden');
  }

  async function openQrModal(instanceName) {
    stopQrPolling();
    state.qrInstance = instanceName;
    $('crmQrTitle').textContent = `Vincular WhatsApp · ${instanceName}`;
    $('crmQrBody').innerHTML = '<div class="cell-sub" style="padding:24px;">Solicitando QR a Contabo...</div>';
    $('crmQrModal').classList.remove('hidden');

    let lastQrBase64 = '';
    let pollingBusy = false;

    const fetchQr = async (silent = false) => {
      if (state.qrInstance !== instanceName || $('crmQrModal').classList.contains('hidden')) {
        stopQrPolling();
        return 'closed';
      }
      if (pollingBusy) return 'busy';
      pollingBusy = true;
      try {
        const res = await api('crm_connect_qr', 'POST', { instanceName });
        if (state.qrInstance !== instanceName || $('crmQrModal').classList.contains('hidden')) {
          stopQrPolling();
          return 'closed';
        }
        const qr = res.qr || {};
        if (qr.state === 'open') {
          stopQrPolling();
          $('crmQrBody').innerHTML = '<div style="padding:20px;"><span class="status-tag status-ok"><span class="status-dot"></span>Esta instancia ya está conectada (open)</span></div>';
          if (silent) toast(`WhatsApp conectado: ${instanceName}`);
          loadCrmOverview(false);
          return 'open';
        }
        if (qr.base64) {
          if (!silent || qr.base64 !== lastQrBase64) {
            lastQrBase64 = qr.base64;
            $('crmQrBody').innerHTML = `
              <div class="qr-box"><img src="${esc(qr.base64)}" alt="QR WhatsApp"></div>
              ${qr.pairingCode ? `<div class="cell-sub" style="margin-top:10px;">Código de vinculación: <strong class="mono">${esc(qr.pairingCode)}</strong></div>` : ''}
              <div class="cell-sub" style="margin-top:8px;">Escanea desde WhatsApp → Dispositivos vinculados. <span class="mono">(auto-verificando cada 4s)</span></div>
            `;
          }
        } else if (!silent || !lastQrBase64) {
          $('crmQrBody').innerHTML = `<div class="cell-sub" style="padding:18px;">Estado actual: <strong>${esc(qr.state || 'pendiente')}</strong>. Esperando QR o presiona Actualizar QR.</div>`;
        }
        return qr.state || 'pending';
      } catch (e) {
        if (!silent) {
          $('crmQrBody').innerHTML = `<div class="alert-box">${esc(e.message)}</div>`;
        }
        return 'error';
      } finally {
        pollingBusy = false;
      }
    };

    const st = await fetchQr(false);
    if (st !== 'open' && st !== 'closed' && !$('crmQrModal').classList.contains('hidden')) {
      state.qrPollTimer = setInterval(() => {
        fetchQr(true);
      }, 4000);
    }
  }

  function renderCrmSection() {
    const d = state.crmData;
    if (!d) return;
    const cfg = d.config || {};
    const evo = d.evolution || {};
    const proxies = d.proxies || [];
    const extApps = d.external_apps || [];
    const latestMonitors = d.monitors?.latest || [];
    const downCount = latestMonitors.filter(m => m.status === 'down').length;
    const orphanCount = (evo.instances || []).filter(i => !i.isMaster && !i.domain && !i.isExternal).length;
    const orData = d.openrouter || {};

    $('crmKpiStrip').innerHTML = `
      <div class="kpi-box">
        <div class="kpi-label">Evolution API (Contabo)</div>
        <div class="kpi-val">${!evo.configured ? 'Sin configurar' : (evo.online ? 'En línea' : 'Sin conexión')}</div>
        <div class="kpi-foot">${evo.online ? `${esc(evo.latency_ms)} ms · ${esc(evo.open)}/${esc(evo.total)} activas${extApps.length > 0 ? ` · ${esc(extApps.length)} app(s) ext.` : ''}${orphanCount > 0 ? ` · ${esc(orphanCount)} huérfana(s)` : ''}` : esc(evo.error || 'Configura URL y API Key')}</div>
      </div>
      <div class="kpi-box">
        <div class="kpi-label">Monitor 24/7 (Tiendas / SSL)</div>
        <div class="kpi-val">${latestMonitors.length ? (downCount === 0 ? 'Todo OK' : `${downCount} alerta(s)`) : 'Sin chequeos'}</div>
        <div class="kpi-foot">${esc(latestMonitors.length)} objetivos vigilados · ${cfg.uptime_kuma_url ? 'Uptime Kuma enlazado' : 'Monitor interno activo'}</div>
      </div>
      <div class="kpi-box">
        <div class="kpi-label">Proxies ISP Estáticos</div>
        <div class="kpi-val">${esc(proxies.length)}</div>
        <div class="kpi-foot">${esc(proxies.filter(p => p.is_active).length)} activos en pool</div>
      </div>
      <div class="kpi-box">
        <div class="kpi-label">OpenRouter IA</div>
        <div class="kpi-val">${orData.configured ? (orData.total_credits !== undefined ? `$${Number(orData.total_credits - (orData.total_usage || 0)).toFixed(2)}` : 'Configurada') : 'Sin clave'}</div>
        <div class="kpi-foot">${orData.total_credits !== undefined ? `Usado: $${Number(orData.total_usage || 0).toFixed(2)} · ${esc(orData.keys_count || 0)} sub-keys` : `Tope base: ${esc(cfg.default_msg_limit || 1500)} msgs / $${Number(cfg.default_usd_limit || 3).toFixed(2)}`}</div>
      </div>
    `;

    document.querySelectorAll('[data-crmtab]').forEach(btn => {
      btn.classList.toggle('active', btn.dataset.crmtab === state.crmSubTab);
    });

    const body = $('crmPanelBody');
    if (state.crmSubTab === 'monitor') renderCrmMonitorTab(body, d);
    else if (state.crmSubTab === 'config') renderCrmConfigTab(body, d);
    else if (state.crmSubTab === 'instances') renderCrmInstancesTab(body, d);
    else if (state.crmSubTab === 'external') renderCrmExternalAppsTab(body, d);
    else if (state.crmSubTab === 'proxies') renderCrmProxiesTab(body, d);
  }

  function renderCrmMonitorTab(body, d) {
    const cfg = d.config || {};
    const evo = d.evolution || {};
    const latest = d.monitors?.latest || [];
    const history = d.monitors?.history || [];
    const worker = d.worker_status || {};
    const ranking = d.usage_ranking || [];
    const jobsPend = Number(d.jobs_pending || 0);
    const masterName = cfg.master_instance || 'ara_superadmin';
    const masterInst = (evo.instances || []).find(i => i.instanceName === masterName);
    const testInstances = Array.from(new Set([masterName, ...(evo.instances || []).map(i => i.instanceName)].filter(Boolean)));

    body.innerHTML = `
      <div class="form-grid-2" style="align-items:start;margin-bottom:14px;">
        <div class="section-block" style="margin-bottom:0;">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:10px;">
            <h4 style="margin:0;">Instancia Maestra Super-Admin (<span class="mono">${esc(masterName)}</span>)</h4>
            ${masterInst
              ? (masterInst.status === 'open'
                ? `<span class="status-tag status-ok"><span class="status-dot"></span>Conectada</span>`
                : `<span class="status-tag status-warn"><span class="status-dot"></span>${esc(masterInst.status)}</span>`)
              : '<span class="status-tag">No creada aún</span>'}
          </div>
          <p class="cell-sub" style="margin:0 0 12px;">Se usa para alertas de caídas por WhatsApp y cobranza de mensualidades a dueños de tiendas.</p>
          <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:10px;">
            ${!masterInst
              ? '<button id="btnCrmCreateMaster" class="btn btn-primary btn-sm" type="button">Crear instancia maestra</button>'
              : `<button id="btnCrmQrMaster" class="btn btn-primary btn-sm" type="button">Ver / Escanear QR</button>
                 <button id="btnCrmRestartMaster" class="btn btn-sm" type="button">Reiniciar</button>`}
            <button id="btnCrmTestEvo" class="btn btn-sm" type="button">Probar conexión Contabo</button>
          </div>
          <div style="border-top:1px solid var(--border);padding-top:10px;margin:8px 0;">
            <div class="cell-sub" style="margin-bottom:6px;">Enviar WhatsApp de prueba</div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
              <select id="crmTestWaInst" class="select" style="min-width:140px;flex:1 1 140px;padding:6px 8px;font-size:12px;">
                ${testInstances.map(name => `<option value="${esc(name)}"${name === masterName ? ' selected' : ''}>${esc(name)}</option>`).join('')}
              </select>
              <input id="crmTestWaPhone" class="input mono" style="min-width:130px;flex:1 1 130px;padding:6px 8px;font-size:12px;" value="${esc(cfg.admin_alert_whatsapp || '')}" placeholder="584121234567">
              <input id="crmTestWaText" class="input" style="min-width:150px;flex:2 1 160px;padding:6px 8px;font-size:12px;" placeholder="Mensaje de prueba (opcional)">
              <button id="btnCrmTestWa" class="btn btn-sm" type="button">Enviar WA</button>
            </div>
          </div>
          <div id="crmTestOut" class="cell-sub mono"></div>
        </div>

        <div class="section-block" style="margin-bottom:0;">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:8px;">
            <h4 style="margin:0;">Integración Uptime Kuma (Contabo)</h4>
            ${cfg.uptime_kuma_url ? `<a class="btn btn-sm" href="${esc(cfg.uptime_kuma_url)}" target="_blank" rel="noopener">Abrir Uptime Kuma</a>` : ''}
          </div>
          <p class="cell-sub" style="margin:0 0 8px;">En Uptime Kuma puedes configurar una notificación <strong>Webhook (POST JSON)</strong> hacia esta URL para registrar cada caída aquí en Super-Admin:</p>
          <div class="code-copy-box">${esc(cfg.kuma_webhook_url || '')}</div>
          <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px;">
            <button id="btnCrmCopyKuma" class="btn btn-sm" type="button">Copiar URL</button>
            <button id="btnCrmRegenKuma" class="btn btn-sm" type="button">Regenerar token</button>
          </div>
          <p class="cell-sub" style="margin:8px 0 0;">Y para alerta directa a tu WhatsApp si VPS 1 cae, usa en Uptime Kuma el endpoint interno de Docker:<br>
            <span class="mono">http://evolution-api:8080/message/sendText/${esc(masterName)}</span> (header <span class="mono">apikey</span>).
          </p>
        </div>
      </div>

      <div class="section-block">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:10px;">
          <h4 style="margin:0;">Worker CLI (<span class="mono">ara-crm-worker</span>) y Ranking de Consumo IA</h4>
          <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
            <span class="status-tag ${worker.alive ? 'status-ok' : 'status-warn'}">
              <span class="status-dot"></span>
              ${worker.alive ? `Worker Activo (PID ${esc(worker.pid || '-')})` : 'Worker sin heartbeat'}
            </span>
            <span class="cell-sub mono">Jobs en cola: ${esc(jobsPend)} · Procesados: ${esc(worker.processed_total || 0)}</span>
            <button id="btnCrmCleanupStale" class="btn btn-sm" type="button">Limpiar sesiones &gt;15d</button>
          </div>
        </div>
        ${ranking.length ? `
          <div class="table-wrap">
            <table>
              <thead><tr><th>Tienda</th><th>Plan</th><th>WhatsApp</th><th>Mensajes IA</th><th>Gasto USD / Tope</th><th>Cola</th></tr></thead>
              <tbody>
                ${ranking.map(r => {
                  const pct = r.ai_monthly_msg_limit > 0 ? Math.round((r.ai_monthly_msg_used / r.ai_monthly_msg_limit) * 100) : 0;
                  const pctCls = pct >= 100 ? 'status-danger' : (pct >= 80 ? 'status-warn' : 'status-ok');
                  return `<tr>
                    <td class="mono">${esc(r.domain)}</td>
                    <td>${esc(r.crm_tier.toUpperCase())} (${esc(r.mode)})</td>
                    <td><span class="status-tag ${r.evolution_status === 'open' ? 'status-ok' : 'status-warn'}">${esc(r.evolution_status)}</span></td>
                    <td class="num"><span class="status-tag ${pctCls}">${esc(r.ai_monthly_msg_used)}/${esc(r.ai_monthly_msg_limit)} (${pct}%)</span></td>
                    <td class="num mono">$${Number(r.ai_current_spend_usd || 0).toFixed(3)} / $${Number(r.ai_monthly_limit_usd || 3).toFixed(2)}</td>
                    <td class="num">${esc(r.jobs_pending || 0)}</td>
                  </tr>`;
                }).join('')}
              </tbody>
            </table>
          </div>
        ` : '<div class="cell-sub">No hay tiendas con consumo CRM activo todavía.</div>'}
      </div>

      <div class="section-block">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:10px;">
          <h4 style="margin:0;">Estado actual de servicios y tiendas (${latest.length})</h4>
          <label style="display:flex;align-items:center;gap:6px;font-size:12px;">
            <input id="chkCrmNotifyFail" type="checkbox"> Enviar alerta WhatsApp si detecta caída al verificar
          </label>
        </div>
        ${latest.length ? `
          <div class="table-wrap">
            <table>
              <thead><tr><th>Objetivo</th><th>Estado</th><th>HTTP / Latencia</th><th>SSL</th><th>Detalle</th><th>Fuente</th><th>Último chequeo</th></tr></thead>
              <tbody>
                ${latest.map(m => {
                  const tag = m.status === 'up' ? 'status-ok' : (m.status === 'warn' ? 'status-warn' : 'status-danger');
                  const lbl = m.status === 'up' ? 'Operativo' : (m.status === 'warn' ? 'Advertencia' : 'Caído');
                  return `<tr>
                    <td class="mono">${esc(m.target)}</td>
                    <td><span class="status-tag ${tag}"><span class="status-dot"></span>${lbl}</span></td>
                    <td class="num">${m.http_code ? `HTTP ${esc(m.http_code)}` : '—'} · ${esc(m.latency_ms)} ms</td>
                    <td class="num">${m.ssl_days !== null && m.ssl_days !== undefined ? `${esc(m.ssl_days)}d` : '—'}</td>
                    <td>${esc(m.message || '—')}</td>
                    <td class="mono">${esc(m.source)}</td>
                    <td class="num">${esc(m.checked_at)}</td>
                  </tr>`;
                }).join('')}
              </tbody>
            </table>
          </div>
        ` : '<div class="cell-sub">Pulsa <strong>Verificar salud ahora</strong> para escanear Contabo Evolution API y todas las tiendas activas.</div>'}
      </div>

      ${history.length ? `
        <div class="section-block" style="margin-bottom:0;">
          <h4>Últimos eventos de monitoreo (${history.length})</h4>
          <div class="table-wrap" style="max-height:240px;overflow-y:auto;">
            <table>
              <thead><tr><th>Fecha</th><th>Objetivo</th><th>Estado</th><th>Detalle</th><th>Fuente</th></tr></thead>
              <tbody>
                ${history.slice(0, 20).map(h => `
                  <tr>
                    <td class="num">${esc(h.checked_at)}</td>
                    <td class="mono">${esc(h.target)}</td>
                    <td><span class="status-tag ${h.status==='up'?'status-ok':(h.status==='warn'?'status-warn':'status-danger')}">${esc(h.status.toUpperCase())}</span></td>
                    <td>${esc(h.message)}</td>
                    <td class="mono">${esc(h.source)}</td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        </div>
      ` : ''}
    `;

    if ($('btnCrmCreateMaster')) {
      $('btnCrmCreateMaster').onclick = async () => {
        try {
          const res = await api('crm_create_instance', 'POST', { instanceName: cfg.master_instance || 'ara_superadmin' });
          toast(res.message);
          await loadCrmOverview(false);
          openQrModal(cfg.master_instance || 'ara_superadmin');
        } catch (err) { toast(err.message, 'err'); }
      };
    }
    if ($('btnCrmQrMaster')) {
      $('btnCrmQrMaster').onclick = () => openQrModal(cfg.master_instance || 'ara_superadmin');
    }
    if ($('btnCrmRestartMaster')) {
      $('btnCrmRestartMaster').onclick = async () => {
        try {
          const res = await api('crm_restart_instance', 'POST', { instanceName: cfg.master_instance || 'ara_superadmin' });
          toast(res.message);
          await loadCrmOverview(false);
        } catch (err) { toast(err.message, 'err'); }
      };
    }
    $('btnCrmTestEvo').onclick = async () => {
      $('crmTestOut').textContent = 'Conectando a Contabo...';
      try {
        const res = await api('crm_test_evolution', 'POST', {});
        $('crmTestOut').textContent = res.message;
        toast(res.message);
        await loadCrmOverview(false);
      } catch (err) {
        $('crmTestOut').textContent = 'Error: ' + err.message;
        toast(err.message, 'err');
      }
    };
    $('btnCrmTestWa').onclick = async () => {
      const btn = $('btnCrmTestWa');
      const instanceName = ($('crmTestWaInst')?.value || masterName).trim();
      const phone = ($('crmTestWaPhone')?.value || '').trim();
      const text = ($('crmTestWaText')?.value || '').trim();
      if (!phone) {
        toast('Indica un número WhatsApp destino para la prueba.', 'err');
        return;
      }
      btn.disabled = true;
      try {
        const res = await api('crm_send_test', 'POST', { instanceName, phone, text });
        toast(res.message);
        $('crmTestOut').textContent = res.message;
      } catch (err) {
        toast(err.message, 'err');
        $('crmTestOut').textContent = 'Error: ' + err.message;
      } finally {
        btn.disabled = false;
      }
    };
    if ($('btnCrmCopyKuma')) {
      $('btnCrmCopyKuma').onclick = () => copyText(cfg.kuma_webhook_url || '', 'URL Webhook de Kuma copiada');
    }
    if ($('btnCrmCleanupStale')) {
      $('btnCrmCleanupStale').onclick = async () => {
        if (!confirm('¿Cerrar sesiones WhatsApp de tiendas suspendidas o desconectadas por más de 15 días para liberar RAM en Contabo?')) return;
        try {
          const res = await api('crm_cleanup_stale', 'POST', { days: 15 });
          toast(res.message);
          await loadCrmOverview(false);
        } catch (err) { toast(err.message, 'err'); }
      };
    }
    if ($('btnCrmRegenKuma')) {
      $('btnCrmRegenKuma').onclick = async () => {
        if (!confirm('¿Regenerar el token del webhook de Uptime Kuma? Tendrás que actualizar la URL en Uptime Kuma.')) return;
        const btn = $('btnCrmRegenKuma');
        btn.disabled = true;
        try {
          const res = await api('crm_save_config', 'POST', { regenerate_kuma_token: true });
          toast(res.message);
          await loadCrmOverview(false);
        } catch (err) {
          toast(err.message, 'err');
          btn.disabled = false;
        }
      };
    }
  }

  function renderCrmConfigTab(body, d) {
    const cfg = d.config || {};
    const prompts = cfg.rubric_prompts || {};
    body.innerHTML = `
      <form id="crmMasterConfigForm">
        <div class="form-grid-2" style="align-items:start;">
          <div class="section-block">
            <h4>Conexión Evolution API (VPS 2 Contabo)</h4>
            <div class="field">
              <label>URL base de Evolution API</label>
              <input id="cfgEvoUrl" class="input mono" value="${esc(cfg.evolution_base_url || '')}" placeholder="http://IP_CONTABO:8080 o http://10.0.0.2:8080">
            </div>
            <div class="field">
              <label>Global API Key ${cfg.has_evolution_key ? `<span class="mono">(${esc(cfg.evolution_key_mask)})</span>` : ''}</label>
              <input id="cfgEvoKey" class="input mono" type="password" placeholder="${cfg.has_evolution_key ? 'Dejar vacío para conservar clave actual' : 'Pega AUTHENTICATION_API_KEY de /opt/ara-evolution/.env'}">
            </div>
            <div class="form-grid-2">
              <div class="field">
                <label>Instancia Maestra Admin</label>
                <input id="cfgMasterInst" class="input mono" value="${esc(cfg.master_instance || 'ara_superadmin')}">
              </div>
              <div class="field">
                <label>WhatsApp Alertas Admin</label>
                <input id="cfgAlertWa" class="input mono" value="${esc(cfg.admin_alert_whatsapp || '')}" placeholder="584121234567">
              </div>
            </div>
            <div class="field">
              <label>URL Uptime Kuma (opcional, si usas subdominio o WireGuard)</label>
              <input id="cfgKumaUrl" class="input mono" value="${esc(cfg.uptime_kuma_url || '')}" placeholder="http://10.0.0.2:3001 o https://status.tudominio.com">
            </div>
          </div>

          <div class="section-block">
            <h4>OpenRouter IA, Groq Audio y Cuotas por Defecto</h4>
            <div class="field">
              <label>OpenRouter Management Key ${cfg.has_openrouter_key ? `<span class="mono">(${esc(cfg.openrouter_key_mask)})</span>` : ''}</label>
              <input id="cfgOrKey" class="input mono" type="password" placeholder="${cfg.has_openrouter_key ? 'Dejar vacío para conservar clave actual' : 'sk-or-v1-... (Management Key)'}">
            </div>
            <div class="field">
              <label>Groq Whisper API Key (Audios) ${cfg.has_groq_key ? `<span class="mono">(${esc(cfg.groq_key_mask)})</span>` : ''}</label>
              <input id="cfgGroqKey" class="input mono" type="password" placeholder="${cfg.has_groq_key ? 'Dejar vacío para conservar clave actual' : 'gsk_...'}">
            </div>
            <div class="form-grid-2">
              <div class="field"><label>Modelo principal</label><input id="cfgModelMain" class="input mono" value="${esc(cfg.default_model || 'qwen/qwen2.5-72b-instruct')}"></div>
              <div class="field"><label>Modelo fallback</label><input id="cfgModelFall" class="input mono" value="${esc(cfg.default_fallback || 'qwen/qwen-turbo')}"></div>
            </div>
            <div class="form-grid-2">
              <div class="field"><label>Modelo Vision (búsqueda foto)</label><input id="cfgModelVis" class="input mono" value="${esc(cfg.default_vision || 'qwen/qwen-vl-plus')}"></div>
              <div class="field"><label>Mensajes IA / mes (barra)</label><input id="cfgMsgLim" class="input num" type="number" min="100" value="${esc(cfg.default_msg_limit ?? 1500)}"></div>
            </div>
            <div class="field"><label>Candado oculto OpenRouter ($ USD/mes)</label><input id="cfgUsdLim" class="input num" type="number" step="0.1" min="0.5" value="${esc(cfg.default_usd_limit ?? 3)}"></div>
          </div>
        </div>

        <div class="section-block">
          <h4>Plantillas maestras de prompt por rubro</h4>
          <div class="form-grid-2">
            <div class="field"><label>General</label><textarea id="prmGeneral" class="textarea">${esc(prompts.general || '')}</textarea></div>
            <div class="field"><label>Ropa y Calzado</label><textarea id="prmRopa" class="textarea">${esc(prompts.ropa || '')}</textarea></div>
            <div class="field"><label>Repuestos Automotrices</label><textarea id="prmRepuestos" class="textarea">${esc(prompts.repuestos || '')}</textarea></div>
            <div class="field"><label>Belleza / Pestañas</label><textarea id="prmBelleza" class="textarea">${esc(prompts.belleza || '')}</textarea></div>
            <div class="field"><label>Joyería y Relojería</label><textarea id="prmJoyeria" class="textarea">${esc(prompts.joyeria || '')}</textarea></div>
            <div class="field"><label>Tecnología y Celulares</label><textarea id="prmTecnologia" class="textarea">${esc(prompts.tecnologia || '')}</textarea></div>
            <div class="field"><label>Farmacia y Salud</label><textarea id="prmFarmacia" class="textarea">${esc(prompts.farmacia || '')}</textarea></div>
            <div class="field"><label>Alimentos y Bebidas</label><textarea id="prmAlimentos" class="textarea">${esc(prompts.alimentos || '')}</textarea></div>
          </div>
          <div class="field"><label>Hogar y Ferretería</label><textarea id="prmHogar" class="textarea">${esc(prompts.hogar || '')}</textarea></div>
        </div>

        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;">
          <span class="cell-sub">${cfg.updated_at ? `Última actualización: ${esc(cfg.updated_at)}` : 'Aún no guardado en disco.'}</span>
          <div style="display:flex;gap:8px;">
            <button id="btnCrmCheckOr" class="btn btn-sm" type="button">Consultar saldo OpenRouter</button>
            <button class="btn btn-primary btn-sm" type="submit">Guardar configuración maestra</button>
          </div>
        </div>
      </form>
    `;

    $('btnCrmCheckOr').onclick = async () => {
      await loadCrmOverview(true);
      toast('Saldo de OpenRouter consultado');
    };

    $('crmMasterConfigForm').onsubmit = async (e) => {
      e.preventDefault();
      try {
        const res = await api('crm_save_config', 'POST', {
          evolution_base_url: $('cfgEvoUrl').value.trim(),
          evolution_global_apikey: $('cfgEvoKey').value.trim(),
          master_instance: $('cfgMasterInst').value.trim(),
          admin_alert_whatsapp: $('cfgAlertWa').value.trim(),
          uptime_kuma_url: $('cfgKumaUrl').value.trim(),
          openrouter_management_key: $('cfgOrKey').value.trim(),
          groq_whisper_key: $('cfgGroqKey').value.trim(),
          default_model: $('cfgModelMain').value.trim(),
          default_fallback: $('cfgModelFall').value.trim(),
          default_vision: $('cfgModelVis').value.trim(),
          default_msg_limit: parseInt($('cfgMsgLim').value || '1500', 10),
          default_usd_limit: parseFloat($('cfgUsdLim').value || '3'),
          rubric_prompts: {
            general: $('prmGeneral').value,
            ropa: $('prmRopa').value,
            repuestos: $('prmRepuestos').value,
            belleza: $('prmBelleza').value,
            joyeria: $('prmJoyeria').value,
            tecnologia: $('prmTecnologia').value,
            farmacia: $('prmFarmacia').value,
            alimentos: $('prmAlimentos').value,
            hogar: $('prmHogar').value,
          },
        });
        toast(res.message);
        await loadCrmOverview(false);
      } catch (err) { toast(err.message, 'err'); }
    };
  }

  function renderCrmInstancesTab(body, d) {
    const evo = d.evolution || {};
    const proxies = d.proxies || [];
    const list = evo.instances || [];
    const orphans = list.filter(i => !i.isMaster && !i.domain && !i.isExternal);

    body.innerHTML = `
      <form id="crmCreateInstForm" class="section-block">
        <h4>Crear nueva instancia en Contabo</h4>
        <div class="form-grid-2" style="align-items:end;">
          <div class="field"><label>Nombre de instancia</label><input id="newInstName" class="input mono" placeholder="ara_prueba" required></div>
          <div class="field">
            <label>Proxy ISP (opcional)</label>
            <select id="newInstProxy" class="select">
              <option value="0">Directo IP Contabo</option>
              ${proxies.map(p => `<option value="${esc(p.id)}">${esc(p.label)} (${esc(p.protocol)})</option>`).join('')}
            </select>
          </div>
        </div>
        <button class="btn btn-primary btn-sm" type="submit">Crear y mostrar QR</button>
      </form>

      ${!evo.configured ? '<div class="cell-sub">Configura primero la URL y API Key de Evolution API en la pestaña Configuración.</div>' : (!evo.online ? `<div class="alert-box">${esc(evo.error || 'Sin conexión con Evolution API')}</div>` : `
        ${orphans.length ? `
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:10px;padding:10px 12px;border:1px solid var(--border);border-radius:var(--radius-sm);">
            <span class="cell-sub">Se detectaron <strong>${esc(orphans.length)}</strong> instancia(s) huérfana(s) sin tienda vinculada en Super-Admin.</span>
            <button id="btnCrmCleanOrphans" class="btn btn-danger btn-sm" type="button">Limpiar huérfanas (${esc(orphans.length)})</button>
          </div>
        ` : ''}
        <div class="table-wrap">
          <table>
            <thead><tr><th>Instancia</th><th>Tienda / Rol</th><th>Estado</th><th>Teléfono</th><th>Proxy ISP</th><th style="text-align:right;">Acciones</th></tr></thead>
            <tbody>
              ${list.length ? list.map(i => {
                const stCls = i.status === 'open' ? 'status-ok' : (i.status === 'connecting' ? 'status-warn' : 'status-danger');
                const roleHtml = i.isMaster
                  ? '<span class="status-tag status-info">Maestra Admin</span>'
                  : (i.domain
                    ? `<span class="mono">${esc(i.domain)}</span>`
                    : (i.isExternal && i.externalApp
                      ? `<span class="status-tag status-info">App: ${esc(i.externalApp.app_name)}</span>`
                      : '<span class="status-tag status-warn">Huérfana</span>'));
                const curProxyId = Number(i.proxy_id || 0);
                return `<tr>
                  <td class="mono cell-primary">${esc(i.instanceName)}</td>
                  <td>${roleHtml}</td>
                  <td><span class="status-tag ${stCls}"><span class="status-dot"></span>${esc(i.status)}</span></td>
                  <td class="mono">${esc(i.phone || '—')}</td>
                  <td>
                    <div style="display:inline-flex;gap:4px;align-items:center;">
                      <select class="select" style="min-width:135px;padding:4px 8px;font-size:12px;" data-inst-proxy-sel="${esc(i.instanceName)}">
                        <option value="0"${curProxyId === 0 ? ' selected' : ''}>Directo Contabo</option>
                        ${proxies.map(p => `<option value="${esc(p.id)}"${curProxyId === Number(p.id) ? ' selected' : ''}>${esc(p.label)} (${esc(p.protocol)})</option>`).join('')}
                      </select>
                      <button class="btn btn-sm" data-inst-proxy-apply="${esc(i.instanceName)}" type="button">Aplicar</button>
                    </div>
                  </td>
                  <td style="text-align:right;">
                    <div style="display:inline-flex;gap:6px;flex-wrap:wrap;justify-content:flex-end;">
                      <button class="btn btn-sm" data-inst-qr="${esc(i.instanceName)}" type="button">QR</button>
                      <button class="btn btn-sm" data-inst-restart="${esc(i.instanceName)}" type="button">Reiniciar</button>
                      <button class="btn btn-sm" data-inst-logout="${esc(i.instanceName)}" type="button">Logout</button>
                      <button class="btn btn-danger btn-sm" data-inst-delete="${esc(i.instanceName)}" type="button">Borrar</button>
                    </div>
                  </td>
                </tr>`;
              }).join('') : '<tr><td colspan="6" style="text-align:center;padding:24px;color:var(--text-muted);">No hay instancias creadas en Contabo todavía.</td></tr>'}
            </tbody>
          </table>
        </div>
      `)}
    `;

    $('crmCreateInstForm').onsubmit = async (e) => {
      e.preventDefault();
      const name = $('newInstName').value.trim();
      try {
        const res = await api('crm_create_instance', 'POST', {
          instanceName: name,
          proxy_id: parseInt($('newInstProxy').value || '0', 10),
        });
        toast(res.message);
        $('newInstName').value = '';
        await loadCrmOverview(false);
        openQrModal(res.result?.instanceName || name);
      } catch (err) { toast(err.message, 'err'); }
    };

    if ($('btnCrmCleanOrphans')) {
      $('btnCrmCleanOrphans').onclick = async () => {
        if (!confirm(`¿ELIMINAR las ${orphans.length} instancia(s) huérfana(s) de Contabo? Las instancias vinculadas a tiendas no se tocarán.`)) return;
        const btn = $('btnCrmCleanOrphans');
        btn.disabled = true;
        btn.textContent = 'Limpiando...';
        let okCount = 0;
        let lastErr = '';
        for (const inst of orphans) {
          try {
            await api('crm_delete_instance', 'POST', { instanceName: inst.instanceName });
            okCount++;
          } catch (err) {
            lastErr = err.message;
          }
        }
        if (okCount > 0) toast(`Eliminadas ${okCount}/${orphans.length} instancia(s) huérfana(s)`);
        if (lastErr) toast(lastErr, 'err');
        await loadCrmOverview(false);
      };
    }

    body.querySelectorAll('[data-inst-proxy-apply]').forEach(b => {
      b.onclick = async () => {
        const instanceName = b.dataset.instProxyApply;
        const sel = Array.from(body.querySelectorAll('[data-inst-proxy-sel]')).find(el => el.dataset.instProxySel === instanceName);
        const proxyId = parseInt(sel?.value || '0', 10);
        b.disabled = true;
        try {
          const res = await api('crm_set_instance_proxy', 'POST', { instanceName, proxy_id: proxyId });
          toast(res.message);
          await loadCrmOverview(false);
        } catch (err) {
          toast(err.message, 'err');
          b.disabled = false;
        }
      };
    });

    body.querySelectorAll('[data-inst-qr]').forEach(b => {
      b.onclick = () => openQrModal(b.dataset.instQr);
    });
    body.querySelectorAll('[data-inst-restart]').forEach(b => {
      b.onclick = async () => {
        try {
          const res = await api('crm_restart_instance', 'POST', { instanceName: b.dataset.instRestart });
          toast(res.message);
          await loadCrmOverview(false);
        } catch (err) { toast(err.message, 'err'); }
      };
    });
    body.querySelectorAll('[data-inst-logout]').forEach(b => {
      b.onclick = async () => {
        if (!confirm(`¿Cerrar sesión WhatsApp de ${b.dataset.instLogout}?`)) return;
        try {
          const res = await api('crm_logout_instance', 'POST', { instanceName: b.dataset.instLogout });
          toast(res.message);
          await loadCrmOverview(false);
        } catch (err) { toast(err.message, 'err'); }
      };
    });
    body.querySelectorAll('[data-inst-delete]').forEach(b => {
      b.onclick = async () => {
        if (!confirm(`¿ELIMINAR permanentemente la instancia ${b.dataset.instDelete} de Contabo?`)) return;
        try {
          const res = await api('crm_delete_instance', 'POST', { instanceName: b.dataset.instDelete });
          toast(res.message);
          await loadCrmOverview(false);
        } catch (err) { toast(err.message, 'err'); }
      };
    });
  }

  function closeSnippetModal() {
    $('crmSnippetModal').classList.add('hidden');
  }

  function openExternalSnippetModal(app, gwUrl) {
    const cleanBase = String(gwUrl || `${window.location.origin}/evo`).replace(/\/+$/, '');
    const inst = app.evolution_instance;
    const key = app.gateway_key;
    const sendUrl = `${cleanBase}/message/sendText/${inst}`;
    const stateUrl = `${cleanBase}/instance/connectionState/${inst}`;
    const curlCmd = [
      `curl -X POST "${sendUrl}" \\`,
      `  -H "apikey: ${key}" \\`,
      `  -H "Content-Type: application/json" \\`,
      `  -d '{"number":"584121234567","text":"Hola desde ${app.app_name}"}'`
    ].join('\n');

    const jsCmd = [
      `await fetch("${sendUrl}", {`,
      `  method: "POST",`,
      `  headers: { "Content-Type": "application/json", "apikey": "${key}" },`,
      `  body: JSON.stringify({ number: "584121234567", text: "Hola desde ${app.app_name}" })`,
      `});`
    ].join('\n');

    const phpCmd = [
      `$ch = curl_init("${sendUrl}");`,
      `curl_setopt_array($ch, [`,
      `  CURLOPT_POST => true,`,
      `  CURLOPT_RETURNTRANSFER => true,`,
      `  CURLOPT_HTTPHEADER => ["Content-Type: application/json", "apikey: ${key}"],`,
      `  CURLOPT_POSTFIELDS => json_encode(["number" => "584121234567", "text" => "Hola"]),`,
      `]);`,
      `$res = curl_exec($ch);`
    ].join('\n');

    $('crmSnippetTitle').textContent = `Guía API Gateway — ${app.app_name}`;
    $('crmSnippetBody').innerHTML = `
      <p class="cell-sub" style="margin:0 0 12px;">
        Esta app está aislada únicamente a la instancia <span class="mono">${esc(inst)}</span>. Contabo permanece oculto detrás de WireGuard.
      </p>
      <div class="form-grid-2" style="margin-bottom:12px;">
        <div>
          <label style="display:block;font-size:11.5px;font-weight:600;margin-bottom:4px;">Base URL (compatible Evolution API v2)</label>
          <div class="code-copy-box">${esc(cleanBase)}</div>
        </div>
        <div>
          <label style="display:block;font-size:11.5px;font-weight:600;margin-bottom:4px;">Header apikey (Gateway Key)</label>
          <div class="code-copy-box">${esc(key)}</div>
        </div>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;">
        <button id="btnSnipCopyBase" class="btn btn-sm" type="button">Copiar Base URL</button>
        <button id="btnSnipCopyKey" class="btn btn-sm" type="button">Copiar Gateway Key</button>
        <button id="btnSnipCopyState" class="btn btn-sm" type="button">Copiar URL Estado WA</button>
      </div>
      <div style="margin-bottom:12px;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">
          <strong style="font-size:12px;">cURL (Enviar WhatsApp)</strong>
          <button id="btnSnipCopyCurl" class="btn btn-sm" type="button">Copiar cURL</button>
        </div>
        <pre class="console" style="max-height:130px;white-space:pre-wrap;word-break:break-all;">${esc(curlCmd)}</pre>
      </div>
      <div style="margin-bottom:12px;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">
          <strong style="font-size:12px;">JavaScript / Node / Apps Web</strong>
          <button id="btnSnipCopyJs" class="btn btn-sm" type="button">Copiar JS</button>
        </div>
        <pre class="console" style="max-height:130px;white-space:pre-wrap;word-break:break-all;">${esc(jsCmd)}</pre>
      </div>
      <div style="margin-bottom:12px;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">
          <strong style="font-size:12px;">PHP</strong>
          <button id="btnSnipCopyPhp" class="btn btn-sm" type="button">Copiar PHP</button>
        </div>
        <pre class="console" style="max-height:130px;white-space:pre-wrap;word-break:break-all;">${esc(phpCmd)}</pre>
      </div>
      <div class="section-block" style="margin-bottom:0;font-size:12px;">
        <strong>Para n8n / Make / Chatwoot / Evolution SDK:</strong><br>
        • <strong>Server URL / Base URL:</strong> <span class="mono">${esc(cleanBase)}</span><br>
        • <strong>API Key:</strong> <span class="mono">${esc(key)}</span><br>
        • <strong>Instance Name:</strong> <span class="mono">${esc(inst)}</span><br>
        ${app.webhook_url ? `• <strong>Webhook entrante hacia tu app:</strong> <span class="mono">${esc(app.webhook_url)}</span> (header <span class="mono">X-CRM-Secret: ${esc(app.webhook_secret || '—')}</span>)` : '• <em>Webhook entrante sin configurar (solo envío saliente activo).</em>'}
      </div>
    `;
    $('btnSnipCopyBase').onclick = () => copyText(cleanBase, 'Base URL copiada');
    $('btnSnipCopyKey').onclick = () => copyText(key, 'Gateway Key copiada');
    $('btnSnipCopyState').onclick = () => copyText(stateUrl, 'URL de estado copiada');
    $('btnSnipCopyCurl').onclick = () => copyText(curlCmd, 'Comando cURL copiado');
    $('btnSnipCopyJs').onclick = () => copyText(jsCmd, 'Código JS copiado');
    $('btnSnipCopyPhp').onclick = () => copyText(phpCmd, 'Código PHP copiado');
    $('crmSnippetModal').classList.remove('hidden');
  }

  function renderCrmExternalAppsTab(body, d) {
    const cfg = d.config || {};
    const evo = d.evolution || {};
    const apps = d.external_apps || [];
    const proxies = d.proxies || [];
    const gwUrl = (cfg.evo_gateway_base_url || `${window.location.origin}/evo`).replace(/\/+$/, '');
    const instMap = new Map((evo.instances || []).map(i => [i.instanceName, i]));
    const orphans = (evo.instances || []).filter(i => !i.isMaster && !i.domain && !i.isExternal);
    const editing = state.extEditingId ? apps.find(a => Number(a.id) === Number(state.extEditingId)) : null;
    if (state.extEditingId && !editing) state.extEditingId = null;

    const suggestInst = (name) => {
      const slug = String(name || '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '');
      if (!slug) return '';
      return (slug.startsWith('ext_') ? slug : 'ext_' + slug).slice(0, 56);
    };

    body.innerHTML = `
      <div class="section-block">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:8px;">
          <h4 style="margin:0;">Gateway HTTPS para Apps de Terceros</h4>
          <button id="btnCopyGwBase" class="btn btn-sm" type="button">Copiar Base URL</button>
        </div>
        <div class="code-copy-box">${esc(gwUrl)}</div>
        <p class="cell-sub" style="margin:8px 0 0;">
          Conecta apps externas (n8n, Make, Chatwoot, sistemas propios, bots o tiendas fuera de ARA) usando esta URL + su <strong>Gateway Key</strong>. Cada app queda aislada a su propia instancia WhatsApp y Contabo no se expone a internet.
        </p>
      </div>

      <form id="crmExtAppForm" class="section-block">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:10px;">
          <h4 style="margin:0;">${editing ? `Editando App Externa: ${esc(editing.app_name)}` : 'Registrar nueva App Externa'}</h4>
          ${editing ? '<button id="btnExtCancelEdit" class="btn btn-sm" type="button">Cancelar edición</button>' : ''}
        </div>
        <input id="extAppId" type="hidden" value="${editing ? esc(editing.id) : '0'}">
        <div class="form-grid-2">
          <div class="field">
            <label>Nombre de la App / Proyecto</label>
            <input id="extAppName" class="input" value="${editing ? esc(editing.app_name) : ''}" placeholder="Ej. n8n Ventas / App Propia / CRM X" required>
          </div>
          <div class="field">
            <label>Instancia Evolution ${editing ? '(fija)' : orphans.length ? '(puedes elegir una huérfana para adoptarla)' : '(ej. ext_mi_app)'}</label>
            <input id="extAppInst" class="input mono" list="extOrphanList" value="${editing ? esc(editing.evolution_instance) : ''}" placeholder="ext_mi_app" ${editing ? 'readonly' : ''}>
            <datalist id="extOrphanList">
              ${orphans.map(o => `<option value="${esc(o.instanceName)}"></option>`).join('')}
            </datalist>
          </div>
        </div>
        <div class="form-grid-2">
          <div class="field">
            <label>Proxy ISP (Anti-Ban)</label>
            <select id="extAppProxy" class="select">
              <option value="0">Directo IP Contabo</option>
              ${proxies.map(p => `<option value="${esc(p.id)}"${editing && Number(editing.proxy_id) === Number(p.id) ? ' selected' : ''}>${esc(p.label)} (${esc(p.protocol)})</option>`).join('')}
            </select>
          </div>
          <div class="field">
            <label>Límite de peticiones (req/min, 0 = sin límite)</label>
            <input id="extAppRpm" class="input num" type="number" min="0" max="6000" value="${editing ? esc(editing.rate_limit_rpm) : '60'}">
          </div>
        </div>
        <div class="form-grid-2">
          <div class="field">
            <label>Webhook URL saliente (para recibir mensajes entrantes, opcional)</label>
            <input id="extAppWhUrl" class="input mono" type="url" value="${editing ? esc(editing.webhook_url) : ''}" placeholder="https://n8n.tudominio.com/webhook/whatsapp">
          </div>
          <div class="field">
            <label>Webhook Secret (header X-CRM-Secret)</label>
            <input id="extAppWhSecret" class="input mono" value="${editing ? esc(editing.webhook_secret) : ''}" placeholder="${editing ? 'Vacío mantiene actual' : 'Autogenerado si se deja vacío'}">
          </div>
        </div>
        <div class="form-grid-2">
          <div class="field">
            <label>Eventos Webhook (CSV)</label>
            <input id="extAppWhEvents" class="input mono" value="${editing ? esc(editing.webhook_events) : 'MESSAGES_UPSERT,CONNECTION_UPDATE,QRCODE_UPDATED'}">
          </div>
          <div class="field">
            <label>IPs permitidas (opcional, CSV/CIDR)</label>
            <input id="extAppAllowedIps" class="input mono" value="${editing ? esc(editing.allowed_ips) : ''}" placeholder="Vacío = cualquier IP con Gateway Key">
          </div>
        </div>
        <div class="form-grid-2" style="align-items:center;">
          <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;margin-bottom:10px;">
            <input id="extAppWhBase64" type="checkbox"${editing && editing.webhook_base64 ? ' checked' : ''}>
            Incluir multimedia en Base64 dentro del webhook (útil para audios/imágenes en n8n/Make)
          </label>
          <div class="field" style="margin-bottom:10px;">
            <input id="extAppNotes" class="input" value="${editing ? esc(editing.notes) : ''}" placeholder="Notas internas (dueño, servicio, ambiente...)">
          </div>
        </div>
        <button id="btnExtSubmit" class="btn btn-primary btn-sm" type="submit">${editing ? 'Guardar cambios y sincronizar' : 'Crear App Externa y mostrar QR'}</button>
      </form>

      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>App / Uso</th>
              <th>Instancia WhatsApp</th>
              <th>Credenciales Gateway &amp; Webhook</th>
              <th style="text-align:right;">Acciones</th>
            </tr>
          </thead>
          <tbody>
            ${apps.length ? apps.map(a => {
              const live = instMap.get(a.evolution_instance);
              const waSt = live ? live.status : 'no_creada';
              const waCls = waSt === 'open' ? 'status-ok' : (waSt === 'connecting' ? 'status-warn' : 'status-danger');
              const isAct = a.status === 'active';
              const proxyObj = proxies.find(p => Number(p.id) === Number(a.proxy_id));
              return `<tr>
                <td>
                  <div class="cell-primary" style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                    <span>${esc(a.app_name)}</span>
                    <span class="status-tag ${isAct ? 'status-ok' : 'status-danger'}">${isAct ? 'Activa' : 'Suspendida'}</span>
                  </div>
                  <div class="cell-sub">${esc(a.requests_count || 0)} reqs · ${esc(a.rate_limit_rpm)} rpm${a.allowed_ips ? ` · IP: ${esc(a.allowed_ips)}` : ''}</div>
                  ${a.last_used_at ? `<div class="cell-sub">Último uso: ${esc(a.last_used_at)}</div>` : ''}
                  ${a.notes ? `<div class="cell-sub">${esc(a.notes)}</div>` : ''}
                </td>
                <td>
                  <div class="mono cell-primary">${esc(a.evolution_instance)}</div>
                  <div style="margin-top:4px;display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
                    <span class="status-tag ${waCls}"><span class="status-dot"></span>${esc(waSt)}</span>
                    ${live?.phone ? `<span class="mono cell-sub">${esc(live.phone)}</span>` : ''}
                  </div>
                  <div class="cell-sub">Proxy: ${proxyObj ? esc(proxyObj.label) : 'Directo Contabo'}</div>
                </td>
                <td>
                  <div style="display:flex;align-items:center;gap:5px;flex-wrap:wrap;margin-bottom:5px;">
                    <span class="mono" style="font-size:12px;" data-ext-key-val="${esc(a.id)}">${esc(a.gateway_key_mask)}</span>
                    <button class="btn btn-sm" data-ext-reveal="${esc(a.id)}" type="button">Ver</button>
                    <button class="btn btn-sm" data-ext-copy="${esc(a.id)}" type="button">Copiar Key</button>
                    <button class="btn btn-sm" data-ext-rotate="${esc(a.id)}" type="button">Rotar</button>
                  </div>
                  <div class="cell-sub" style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                    <span class="mono" style="max-width:240px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="${esc(a.webhook_url || 'Sin webhook')}">${a.webhook_url ? esc(a.webhook_url) : 'Sin webhook saliente'}</span>
                    ${a.webhook_url ? `<button class="btn btn-sm" data-ext-test-wh="${esc(a.id)}" type="button">Probar</button>` : ''}
                  </div>
                </td>
                <td style="text-align:right;">
                  <div style="display:inline-flex;gap:5px;flex-wrap:wrap;justify-content:flex-end;">
                    <button class="btn btn-sm" data-ext-snippet="${esc(a.id)}" type="button">Guía / API</button>
                    <button class="btn btn-sm" data-ext-qr="${esc(a.evolution_instance)}" type="button">QR</button>
                    <button class="btn btn-sm" data-ext-edit="${esc(a.id)}" type="button">Editar</button>
                    <button class="btn btn-sm" data-ext-toggle="${esc(a.id)}" type="button">${isAct ? 'Suspender' : 'Activar'}</button>
                    <button class="btn btn-sm" data-ext-restart="${esc(a.evolution_instance)}" type="button">Reiniciar</button>
                    <button class="btn btn-danger btn-sm" data-ext-del="${esc(a.id)}" type="button">Eliminar</button>
                  </div>
                </td>
              </tr>`;
            }).join('') : '<tr><td colspan="4" style="text-align:center;padding:24px;color:var(--text-muted);">No hay apps externas registradas todavía. Registra la primera arriba.</td></tr>'}
          </tbody>
        </table>
      </div>
    `;

    $('btnCopyGwBase').onclick = () => copyText(gwUrl, 'Base URL del Gateway copiada');

    if ($('btnExtCancelEdit')) {
      $('btnExtCancelEdit').onclick = () => {
        state.extEditingId = null;
        renderCrmExternalAppsTab(body, d);
      };
    }

    if (!editing) {
      let instTouched = false;
      $('extAppInst').addEventListener('input', () => {
        instTouched = $('extAppInst').value.trim() !== '';
      });
      $('extAppName').addEventListener('input', () => {
        if (!instTouched) {
          $('extAppInst').value = suggestInst($('extAppName').value);
        }
      });
    }

    $('crmExtAppForm').onsubmit = async (e) => {
      e.preventDefault();
      const btn = $('btnExtSubmit');
      const orig = btn.textContent;
      btn.disabled = true;
      btn.textContent = 'Guardando...';
      try {
        const res = await api('crm_save_external_app', 'POST', {
          id: parseInt($('extAppId').value || '0', 10),
          app_name: $('extAppName').value.trim(),
          evolution_instance: $('extAppInst').value.trim(),
          proxy_id: parseInt($('extAppProxy').value || '0', 10),
          rate_limit_rpm: parseInt($('extAppRpm').value || '60', 10),
          webhook_url: $('extAppWhUrl').value.trim(),
          webhook_secret: $('extAppWhSecret').value.trim(),
          webhook_events: $('extAppWhEvents').value.trim(),
          allowed_ips: $('extAppAllowedIps').value.trim(),
          webhook_base64: $('extAppWhBase64').checked,
          notes: $('extAppNotes').value.trim(),
          apply_proxy: true,
        });
        toast(res.message, res.result?.warning ? 'err' : 'ok');
        const wasNew = !editing;
        const createdInst = res.app?.evolution_instance || '';
        state.extEditingId = null;
        await loadCrmOverview(false);
        if (wasNew && createdInst && !res.result?.reused_instance) {
          openQrModal(createdInst);
        }
      } catch (err) {
        toast(err.message, 'err');
      } finally {
        btn.disabled = false;
        btn.textContent = orig;
      }
    };

    body.querySelectorAll('[data-ext-reveal]').forEach(b => {
      b.onclick = () => {
        const id = Number(b.dataset.extReveal);
        const app = apps.find(x => Number(x.id) === id);
        const span = body.querySelector(`[data-ext-key-val="${id}"]`);
        if (!app || !span) return;
        const showing = b.dataset.shown === '1';
        span.textContent = showing ? app.gateway_key_mask : app.gateway_key;
        b.dataset.shown = showing ? '0' : '1';
        b.textContent = showing ? 'Ver' : 'Ocultar';
      };
    });

    body.querySelectorAll('[data-ext-copy]').forEach(b => {
      b.onclick = () => {
        const app = apps.find(x => Number(x.id) === Number(b.dataset.extCopy));
        if (app) copyText(app.gateway_key, `Gateway Key de "${app.app_name}" copiada`);
      };
    });

    body.querySelectorAll('[data-ext-rotate]').forEach(b => {
      b.onclick = async () => {
        const app = apps.find(x => Number(x.id) === Number(b.dataset.extRotate));
        if (!app || !confirm(`¿Regenerar la Gateway Key de "${app.app_name}"? La clave anterior dejará de funcionar de inmediato.`)) return;
        try {
          const res = await api('crm_rotate_external_key', 'POST', { id: app.id });
          toast(res.message);
          await loadCrmOverview(false);
        } catch (err) { toast(err.message, 'err'); }
      };
    });

    body.querySelectorAll('[data-ext-test-wh]').forEach(b => {
      b.onclick = async () => {
        const orig = b.textContent;
        b.disabled = true;
        b.textContent = '...';
        try {
          const res = await api('crm_test_external_webhook', 'POST', { id: parseInt(b.dataset.extTestWh, 10) });
          toast(res.message);
        } catch (err) {
          toast(err.message, 'err');
        } finally {
          b.disabled = false;
          b.textContent = orig;
        }
      };
    });

    body.querySelectorAll('[data-ext-snippet]').forEach(b => {
      b.onclick = () => {
        const app = apps.find(x => Number(x.id) === Number(b.dataset.extSnippet));
        if (app) openExternalSnippetModal(app, gwUrl);
      };
    });

    body.querySelectorAll('[data-ext-qr]').forEach(b => {
      b.onclick = () => openQrModal(b.dataset.extQr);
    });

    body.querySelectorAll('[data-ext-edit]').forEach(b => {
      b.onclick = () => {
        state.extEditingId = parseInt(b.dataset.extEdit, 10);
        renderCrmExternalAppsTab(body, d);
        body.scrollIntoView({ behavior: 'smooth', block: 'start' });
      };
    });

    body.querySelectorAll('[data-ext-toggle]').forEach(b => {
      b.onclick = async () => {
        try {
          const res = await api('crm_toggle_external_app', 'POST', { id: parseInt(b.dataset.extToggle, 10) });
          toast(res.message);
          await loadCrmOverview(false);
        } catch (err) { toast(err.message, 'err'); }
      };
    });

    body.querySelectorAll('[data-ext-restart]').forEach(b => {
      b.onclick = async () => {
        try {
          const res = await api('crm_restart_instance', 'POST', { instanceName: b.dataset.extRestart });
          toast(res.message);
          await loadCrmOverview(false);
        } catch (err) { toast(err.message, 'err'); }
      };
    });

    body.querySelectorAll('[data-ext-del]').forEach(b => {
      b.onclick = async () => {
        const app = apps.find(x => Number(x.id) === Number(b.dataset.extDel));
        if (!app) return;
        if (!confirm(`¿Eliminar la app externa "${app.app_name}" (${app.evolution_instance})?`)) return;
        const delInst = confirm(`¿Deseas ELIMINAR también la instancia "${app.evolution_instance}" en Evolution API (Contabo)?\n\nAceptar = Eliminar app e instancia WhatsApp\nCancelar = Eliminar solo el acceso Gateway y conservar la instancia`);
        try {
          const res = await api('crm_delete_external_app', 'POST', { id: app.id, delete_instance: delInst });
          toast(res.message);
          if (Number(state.extEditingId) === Number(app.id)) state.extEditingId = null;
          await loadCrmOverview(false);
        } catch (err) { toast(err.message, 'err'); }
      };
    });
  }

  function renderCrmProxiesTab(body, d) {
    const proxies = d.proxies || [];
    body.innerHTML = `
      <form id="crmProxyForm" class="section-block">
        <h4>Agregar Proxy ISP Estático (para aislar tiendas en Contabo)</h4>
        <div class="form-grid-2">
          <div class="field"><label>Etiqueta</label><input id="pxLabel" class="input" placeholder="ISP EE.UU. #1 (Tiendas 1-10)" required></div>
          <div class="field">
            <label>Protocolo</label>
            <select id="pxProto" class="select"><option value="socks5">SOCKS5 (Recomendado)</option><option value="http">HTTP</option><option value="https">HTTPS</option></select>
          </div>
        </div>
        <div class="form-grid-2">
          <div class="field"><label>Host / IP</label><input id="pxHost" class="input mono" placeholder="192.0.2.10" required></div>
          <div class="field"><label>Puerto</label><input id="pxPort" class="input num" type="number" min="1" max="65535" placeholder="1080" required></div>
        </div>
        <div class="form-grid-2">
          <div class="field"><label>Usuario</label><input id="pxUser" class="input mono"></div>
          <div class="field"><label>Contraseña</label><input id="pxPass" class="input mono" type="password"></div>
        </div>
        <div class="field"><label>Notas (proveedor, vencimiento)</label><input id="pxNotes" class="input" placeholder="Proxy-Seller / IPRoyal..."></div>
        <button class="btn btn-primary btn-sm" type="submit">Guardar Proxy ISP</button>
      </form>

      <div class="table-wrap">
        <table>
          <thead><tr><th>Etiqueta</th><th>Endpoint</th><th>Usuario</th><th>Tiendas asignadas</th><th>Notas</th><th style="text-align:right;">Acción</th></tr></thead>
          <tbody>
            ${proxies.length ? proxies.map(p => `<tr>
              <td class="cell-primary">${esc(p.label)}</td>
              <td class="mono">${esc(p.protocol)}://${esc(p.host)}:${esc(p.port)}</td>
              <td class="mono">${esc(p.username || '—')}</td>
              <td class="num">${esc(p.assigned_cnt)}</td>
              <td>${esc(p.notes || '—')}</td>
              <td style="text-align:right;">
                <div style="display:inline-flex;gap:6px;justify-content:flex-end;">
                  <button class="btn btn-sm" data-test-proxy="${esc(p.id)}" type="button">Probar</button>
                  <button class="btn btn-danger btn-sm" data-del-proxy="${esc(p.id)}" type="button">Eliminar</button>
                </div>
              </td>
            </tr>`).join('') : '<tr><td colspan="6" style="text-align:center;padding:24px;color:var(--text-muted);">No hay proxies registrados. Puedes operar directo con Contabo o agregar proxies ISP aquí.</td></tr>'}
          </tbody>
        </table>
      </div>
    `;

    $('crmProxyForm').onsubmit = async (e) => {
      e.preventDefault();
      try {
        const res = await api('crm_save_proxy', 'POST', {
          label: $('pxLabel').value.trim(),
          protocol: $('pxProto').value,
          host: $('pxHost').value.trim(),
          port: parseInt($('pxPort').value || '0', 10),
          username: $('pxUser').value.trim(),
          password: $('pxPass').value,
          notes: $('pxNotes').value.trim(),
        });
        toast(res.message);
        await loadCrmOverview(false);
      } catch (err) { toast(err.message, 'err'); }
    };

    body.querySelectorAll('[data-test-proxy]').forEach(b => {
      b.onclick = async () => {
        const orig = b.textContent;
        b.disabled = true;
        b.textContent = 'Probando...';
        try {
          const res = await api('crm_test_proxy', 'POST', { id: parseInt(b.dataset.testProxy, 10) });
          toast(res.message);
        } catch (err) {
          toast(err.message, 'err');
        } finally {
          b.disabled = false;
          b.textContent = orig;
        }
      };
    });

    body.querySelectorAll('[data-del-proxy]').forEach(b => {
      b.onclick = async () => {
        if (!confirm('¿Eliminar este proxy del pool?')) return;
        try {
          const res = await api('crm_delete_proxy', 'POST', { id: parseInt(b.dataset.delProxy, 10) });
          toast(res.message);
          await loadCrmOverview(false);
        } catch (err) { toast(err.message, 'err'); }
      };
    });
  }

  // Event bindings
  $('loginForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    $('loginErr').classList.add('hidden');
    $('loginSubmit').disabled = true;
    try {
      const res = await api('login', 'POST', {
        username: $('loginUser').value.trim(),
        password: $('loginPass').value,
        totp_code: $('loginTotp').value.trim(),
      });
      state.csrfToken   = res.csrf_token;
      state.username    = res.username;
      state.totpEnabled = !!res.totp_enabled;
      $('loginPass').value = '';
      $('loginTotp').value = '';
      $('loginTotpField').classList.add('hidden');
      showApp();
      await Promise.all([loadDashboard(false), loadUnlinked()]);
    } catch (err) {
      if (err.payload && err.payload.totp_required) {
        $('loginTotpField').classList.remove('hidden');
        $('loginTotp').focus();
      }
      $('loginErr').textContent = err.message;
      $('loginErr').classList.remove('hidden');
    } finally {
      $('loginSubmit').disabled = false;
    }
  });

  document.querySelectorAll('.nav-item[data-sec]').forEach(btn => {
    btn.addEventListener('click', () => switchSection(btn.dataset.sec));
  });

  $('btnMobileMenu').addEventListener('click', () => $('sidebar').classList.toggle('open'));
  $('btnToggleTheme').addEventListener('click', () => {
    const cur = document.documentElement.getAttribute('data-theme') || 'light';
    applyTheme(cur === 'dark' ? 'light' : 'dark');
  });
  $('btnSyncNow').addEventListener('click', async () => {
    $('btnSyncNow').disabled = true;
    await Promise.all([loadDashboard(true), loadUnlinked()]);
    $('btnSyncNow').disabled = false;
    toast('Panel sincronizado en vivo');
  });
  $('btnLogout').addEventListener('click', async () => {
    try { await api('logout', 'POST', {}); } catch (_) {}
    showLogin();
  });

  // Search & shortcuts
  $('searchInput').addEventListener('input', (e) => {
    state.search = e.target.value;
    renderTenantsTable();
  });
  document.addEventListener('keydown', (e) => {
    if ((e.key === '/' || ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k')) && state.authenticated && !['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName)) {
      e.preventDefault();
      switchSection('tenants');
      $('searchInput').focus();
    }
    if (e.key === 'Escape') {
      closeDrawer();
      $('newTenantModal').classList.add('hidden');
      closeQrModal();
    }
  });

  // Filters & sorting
  document.querySelectorAll('[data-filter]').forEach(btn => {
    btn.addEventListener('click', () => {
      document.querySelectorAll('[data-filter]').forEach(b => b.classList.remove('active'));
      btn.classList.add('active');
      state.filter = btn.dataset.filter;
      renderTenantsTable();
    });
  });
  document.querySelectorAll('th.sortable').forEach(th => {
    th.addEventListener('click', () => {
      const col = th.dataset.sort;
      if (state.sortBy === col) state.sortDir = state.sortDir === 'asc' ? 'desc' : 'asc';
      else { state.sortBy = col; state.sortDir = 'asc'; }
      renderTenantsTable();
    });
  });

  // Open drawer
  $('tenantsTableBody').addEventListener('click', (e) => {
    const target = e.target.closest('[data-open-drawer]');
    if (!target) return;
    openDrawer(target.dataset.openDrawer);
  });
  $('btnCloseDrawer').addEventListener('click', closeDrawer);
  $('drawerBackdrop').addEventListener('click', (e) => {
    if (e.target === $('drawerBackdrop')) closeDrawer();
  });
  document.querySelectorAll('.drawer-tab').forEach(btn => {
    btn.addEventListener('click', () => {
      state.drawerTab = btn.dataset.dtab;
      renderDrawer();
    });
  });

  // Unlinked toggle & link action
  $('btnToggleUnlinked').addEventListener('click', () => {
    $('unlinkedTableWrap').classList.toggle('hidden');
  });
  $('unlinkedBody').addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-link-domain]');
    if (!btn) return;
    const domain = btn.dataset.linkDomain;
    if (!confirm(`¿Vincular ${domain} al núcleo compartido ahora? Se respaldarán su Vhost y código actual antes de aplicar el cambio.`)) return;
    btn.disabled = true;
    btn.textContent = 'Vinculando...';
    try {
      const res = await api('link_existing', 'POST', { domain });
      toast(res.message);
      await Promise.all([loadDashboard(true), loadUnlinked()]);
    } catch (err) {
      toast(err.message, 'err');
      btn.disabled = false;
      btn.textContent = 'Vincular al núcleo';
    }
  });

  // Provision new tenant
  $('btnNewTenant').addEventListener('click', () => {
    $('newTenantForm').reset();
    $('newTenantModal').classList.remove('hidden');
  });
  $('btnCloseNewTenant').addEventListener('click', () => $('newTenantModal').classList.add('hidden'));
  $('ntDomain').addEventListener('input', (e) => {
    if (!$('ntUser').dataset.touched) {
      const slug = e.target.value.toLowerCase().replace(/^www\./, '').split('.')[0].replace(/[^a-z0-9]/g, '').slice(0, 18);
      $('ntUser').value = slug;
    }
  });
  $('ntUser').addEventListener('input', () => { $('ntUser').dataset.touched = '1'; });
  $('newTenantForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = $('ntSubmit');
    btn.disabled = true;
    btn.textContent = 'Aprovisionando...';
    try {
      const res = await api('provision_new', 'POST', {
        domain: $('ntDomain').value.trim(),
        site_user: $('ntUser').value.trim(),
        store_name: $('ntStoreName').value.trim(),
        admin_password: $('ntAdminPass').value,
        plan: $('ntPlan').value,
        monthly_price: parseFloat($('ntPrice').value || '0'),
        owner_name: $('ntOwner').value.trim(),
        owner_phone: $('ntPhone').value.trim(),
      });
      $('newTenantModal').classList.add('hidden');
      toast(res.message + (res.result?.ssl_installed ? ' (SSL emitido)' : ' (apunta DNS para emitir SSL)'));
      await loadDashboard(true);
    } catch (err) {
      toast(err.message, 'err');
    } finally {
      btn.disabled = false;
      btn.textContent = 'Crear tienda';
    }
  });

  // Core actions & rollback
  async function runGlobal(task) {
    $('coreConsole').textContent = `Ejecutando ${task} sobre todas las tiendas...`;
    try {
      const res = await api('run_global_task', 'POST', { task });
      $('coreConsole').textContent = res.output || 'Completado.';
      toast(`Tarea ${task} finalizada`);
      await loadDashboard(true);
    } catch (e) {
      $('coreConsole').textContent = 'ERROR: ' + e.message;
      toast(e.message, 'err');
    }
  }
  $('btnMigrateAll').addEventListener('click', () => runGlobal('migrate'));
  $('btnCronAll').addEventListener('click', () => runGlobal('cron'));
  $('btnReloadFpm').addEventListener('click', async () => {
    try {
      const res = await api('reload_fpm', 'POST', {});
      $('coreConsole').textContent = res.message;
      toast(res.message);
    } catch (e) { toast(e.message, 'err'); }
  });
  $('releasesBody').addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-rollback]');
    if (!btn) return;
    const rel = btn.dataset.rollback;
    if (!confirm(`¿Cambiar todas las tiendas a la release ${rel} y recargar PHP-FPM?`)) return;
    btn.disabled = true;
    try {
      const res = await api('rollback_core', 'POST', { release_id: rel });
      $('coreConsole').textContent = res.message;
      toast(res.message);
      await loadDashboard(false);
    } catch (err) {
      toast(err.message, 'err');
      btn.disabled = false;
    }
  });

  // Audit / Logs subtabs
  document.querySelectorAll('[data-audittab]').forEach(btn => {
    btn.addEventListener('click', () => {
      document.querySelectorAll('[data-audittab]').forEach(b => b.classList.remove('active'));
      btn.classList.add('active');
      state.auditSubTab = btn.dataset.audittab;
      loadAuditOrLogs();
    });
  });
  $('btnReloadAudit').addEventListener('click', loadAuditOrLogs);

  // CRM & Evolution API subtabs & QR modal
  document.querySelectorAll('[data-crmtab]').forEach(btn => {
    btn.addEventListener('click', () => {
      state.crmSubTab = btn.dataset.crmtab;
      renderCrmSection();
    });
  });
  $('btnCrmRefresh').addEventListener('click', async () => {
    $('btnCrmRefresh').disabled = true;
    await loadCrmOverview(false);
    $('btnCrmRefresh').disabled = false;
    toast('CRM y Evolution API actualizados');
  });
  $('btnCrmRunMonitor').addEventListener('click', async () => {
    const btn = $('btnCrmRunMonitor');
    btn.disabled = true;
    btn.textContent = 'Verificando...';
    try {
      const notify = $('chkCrmNotifyFail') ? $('chkCrmNotifyFail').checked : false;
      const res = await api('crm_run_monitor', 'POST', { notify });
      toast(res.message);
      await loadCrmOverview(false);
    } catch (err) { toast(err.message, 'err'); }
    finally {
      btn.disabled = false;
      btn.textContent = 'Verificar salud ahora';
    }
  });
  $('btnCloseQrModal').addEventListener('click', closeQrModal);
  $('crmQrModal').addEventListener('click', (e) => {
    if (e.target === $('crmQrModal')) closeQrModal();
  });
  $('btnRefreshQrModal').addEventListener('click', () => {
    if (state.qrInstance) openQrModal(state.qrInstance);
  });
  $('btnCloseSnippetModal').addEventListener('click', closeSnippetModal);
  $('crmSnippetModal').addEventListener('click', (e) => {
    if (e.target === $('crmSnippetModal')) closeSnippetModal();
  });

  // Security forms
  $('secPassForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    if ($('secNewPass').value !== $('secConfPass').value) {
      toast('Las contraseñas no coinciden.', 'err');
      return;
    }
    try {
      const res = await api('change_password', 'POST', {
        current_password: $('secCurPass').value,
        new_password: $('secNewPass').value,
      });
      $('secPassForm').reset();
      toast(res.message);
    } catch (err) { toast(err.message, 'err'); }
  });

  $('btnTotpGenerate').addEventListener('click', async () => {
    try {
      const res = await api('totp_setup', 'POST', {});
      $('totpSecretOut').textContent = res.secret;
      $('totpUriOut').textContent = res.uri;
      $('totpSetupResult').classList.remove('hidden');
    } catch (err) { toast(err.message, 'err'); }
  });
  $('totpVerifyForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await api('totp_enable', 'POST', { code: $('totpCodeInput').value.trim() });
      state.totpEnabled = true;
      $('totpCodeInput').value = '';
      $('totpSetupResult').classList.add('hidden');
      renderSecuritySection();
      toast(res.message);
    } catch (err) { toast(err.message, 'err'); }
  });
  $('totpDisableForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await api('totp_disable', 'POST', { password: $('totpDisablePass').value });
      state.totpEnabled = false;
      $('totpDisablePass').value = '';
      renderSecuritySection();
      toast(res.message);
    } catch (err) { toast(err.message, 'err'); }
  });

  if (state.authenticated) {
    Promise.all([loadDashboard(false), loadUnlinked()]);
  }
})();
