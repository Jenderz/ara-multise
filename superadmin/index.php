<?php
require_once __DIR__ . '/lib/bootstrap.php';
saSendSecurityHeaders(false);
saStartSession();
$initialAuth = saIsAuthenticated();
$initialCsrf = saGetCsrfToken();
$initialUser = $initialAuth ? ($_SESSION['sa_user'] ?? 'admin') : '';
$authCfg     = saLoadAuthConfig();
$totpEnabled = !empty($authCfg['totp_enabled']);
$cssVer      = (string)(@filemtime(__DIR__ . '/assets/app.css') ?: '20261203');
$jsVer       = (string)(@filemtime(__DIR__ . '/assets/app.js') ?: '20261203');
?><!DOCTYPE html>
<html lang="es" data-theme="light">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title>ARA Console — Administración de Núcleo</title>
  <link rel="stylesheet" href="assets/app.css?v=<?= $cssVer ?>">
</head>
<body>

  <!-- LOGIN -->
  <div id="loginView" class="login-shell <?= $initialAuth ? 'hidden' : '' ?>">
    <form id="loginForm" class="login-box">
      <div class="login-brand">
        <span class="logo-mark">A</span>
        <span>ARA Console</span>
      </div>
      <h1>Iniciar sesión</h1>
      <p class="login-sub">Acceso restringido al administrador del núcleo.</p>
      <div id="loginErr" class="alert-box hidden"></div>
      <div class="field">
        <label for="loginUser">Usuario</label>
        <input id="loginUser" class="input" type="text" autocomplete="username" value="admin" required>
      </div>
      <div class="field">
        <label for="loginPass">Contraseña</label>
        <input id="loginPass" class="input" type="password" autocomplete="current-password" required>
      </div>
      <div id="loginTotpField" class="field hidden">
        <label for="loginTotp">Código 2FA (6 dígitos)</label>
        <input id="loginTotp" class="input mono" type="text" inputmode="numeric" maxlength="6" autocomplete="one-time-code" placeholder="000000">
      </div>
      <button id="loginSubmit" class="btn btn-primary btn-full" type="submit">Entrar</button>
    </form>
  </div>

  <!-- APP SHELL -->
  <div id="appView" class="app-shell <?= $initialAuth ? '' : 'hidden' ?>">
    <aside id="sidebar" class="sidebar">
      <div class="sidebar-head">
        <div class="sidebar-logo">
          <span class="logo-mark">A</span>
          <span>ARA Console</span>
        </div>
      </div>

      <nav class="sidebar-nav">
        <div class="nav-group-label">Operación</div>
        <button class="nav-item active" data-sec="tenants">
          <span class="nav-item-left">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
            Tiendas
          </span>
          <span id="navCountTenants" class="nav-count">0</span>
        </button>
        <button class="nav-item" data-sec="billing">
          <span class="nav-item-left">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>
            Facturación
          </span>
        </button>
        <button class="nav-item" data-sec="crm">
          <span class="nav-item-left">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"/></svg>
            CRM &amp; Evolution
          </span>
        </button>

        <div class="nav-group-label">Infraestructura</div>
        <button class="nav-item" data-sec="core">
          <span class="nav-item-left">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><rect x="2" y="3" width="20" height="8" rx="1"/><rect x="2" y="13" width="20" height="8" rx="1"/><line x1="6" y1="7" x2="6.01" y2="7"/><line x1="6" y1="17" x2="6.01" y2="17"/></svg>
            Núcleo y Releases
          </span>
        </button>
        <button class="nav-item" data-sec="audit">
          <span class="nav-item-left">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
            Auditoría y Logs
          </span>
        </button>
        <button class="nav-item" data-sec="security">
          <span class="nav-item-left">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
            Seguridad
          </span>
        </button>
      </nav>

      <div class="sidebar-foot">
        <div class="sys-mini"><span>Versión App</span><span id="sidebarAppVer" class="mono" style="font-weight:600;color:var(--ok);">—</span></div>
        <div class="sys-mini"><span>Release</span><span id="sidebarRelease" class="mono">—</span></div>
        <div class="sys-mini"><span>RAM / Disco</span><span class="num"><span id="sidebarRam">0%</span> · <span id="sidebarDisk">0%</span></span></div>
        <div class="sidebar-user-row">
          <span id="sidebarUser" style="font-weight:500;color:var(--text);"><?= htmlspecialchars($initialUser, ENT_QUOTES, 'UTF-8') ?></span>
          <div style="display:flex;gap:6px;">
            <button id="btnToggleTheme" class="btn btn-sm" type="button">Tema oscuro</button>
            <button id="btnLogout" class="btn btn-sm" type="button">Salir</button>
          </div>
        </div>
      </div>
    </aside>

    <div class="main-col">
      <header class="topbar">
        <div class="topbar-left">
          <button id="btnMobileMenu" class="btn btn-sm mobile-menu-btn" type="button">Menú</button>
          <span id="topbarTitle" class="topbar-title">Tiendas</span>
        </div>
        <div class="topbar-right">
          <span id="syncMeta" class="sync-meta num">—</span>
          <button id="btnSyncNow" class="btn btn-sm" type="button">Sincronizar</button>
          <button id="btnNewTenant" class="btn btn-primary btn-sm" type="button">Nueva tienda</button>
        </div>
      </header>

      <main class="content">
        <!-- SECCIÓN TIENDAS -->
        <section id="sec-tenants">
          <div id="kpiStrip" class="kpi-strip"></div>

          <div id="unlinkedBar" class="unlinked-bar hidden">
            <div class="unlinked-head">
              <div>
                <strong id="unlinkedCountText">Sitios pendientes</strong>
                <div class="cell-sub">Puedes vincularlos al núcleo compartido en 1 clic conservando sus archivos en File Manager.</div>
              </div>
              <button id="btnToggleUnlinked" class="btn btn-sm" type="button">Ver pendientes</button>
            </div>
            <div id="unlinkedTableWrap" class="table-wrap hidden" style="border-top:1px solid var(--border);">
              <table>
                <thead>
                  <tr><th>Dominio / Ruta</th><th>Usuario Linux</th><th>Uploads</th><th>Configuración</th><th style="text-align:right;">Acción</th></tr>
                </thead>
                <tbody id="unlinkedBody"></tbody>
              </table>
            </div>
          </div>

          <div class="panel">
            <div class="toolbar">
              <input id="searchInput" class="input search-input" type="search" placeholder="Filtrar tiendas... (atajo: /)">
              <div class="seg-group">
                <button class="seg-btn active" data-filter="all" type="button">Todas</button>
                <button class="seg-btn" data-filter="active" type="button">Activas</button>
                <button class="seg-btn" data-filter="suspended" type="button">Suspendidas</button>
                <button class="seg-btn" data-filter="due" type="button">Por vencer</button>
              </div>
            </div>
            <div class="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th class="sortable" data-sort="domain">Tienda / Dominio</th>
                    <th>Estado / BD</th>
                    <th class="sortable" data-sort="due">Plan / Corte</th>
                    <th class="sortable" data-sort="revenue">Actividad</th>
                    <th class="sortable" data-sort="uploads">Disco / Módulos</th>
                    <th>SSL</th>
                    <th style="text-align:right;">Detalle</th>
                  </tr>
                </thead>
                <tbody id="tenantsTableBody">
                  <tr><td colspan="7" style="text-align:center;padding:28px;color:var(--text-muted);">Cargando tiendas...</td></tr>
                </tbody>
              </table>
            </div>
          </div>
        </section>

        <!-- SECCIÓN FACTURACIÓN -->
        <section id="sec-billing" class="hidden">
          <div class="kpi-strip" style="grid-template-columns:repeat(2,minmax(0,1fr));max-width:680px;">
            <div class="kpi-box">
              <div class="kpi-label">Cobrado este mes</div>
              <div id="billingMonthTotal" class="kpi-val">$0.00</div>
            </div>
            <div class="kpi-box">
              <div class="kpi-label">MRR proyectado (tiendas activas)</div>
              <div id="billingMrrTotal" class="kpi-val">$0.00</div>
            </div>
          </div>
          <div class="panel">
            <div class="panel-head"><h3 class="panel-title">Historial de pagos registrados</h3></div>
            <div class="table-wrap">
              <table>
                <thead>
                  <tr><th>Fecha</th><th>Dominio</th><th>Monto</th><th>Método</th><th>Referencia</th><th>Extensión</th><th>Registrado por</th></tr>
                </thead>
                <tbody id="paymentsBody"></tbody>
              </table>
            </div>
          </div>
        </section>

        <!-- SECCIÓN CRM & EVOLUTION API -->
        <section id="sec-crm" class="hidden">
          <div id="crmKpiStrip" class="kpi-strip"></div>
          <div class="panel">
            <div class="toolbar">
              <div class="seg-group">
                <button class="seg-btn active" data-crmtab="monitor" type="button">Monitor 24/7 y Estado</button>
                <button class="seg-btn" data-crmtab="config" type="button">Configuración Evolution &amp; IA</button>
                <button class="seg-btn" data-crmtab="instances" type="button">Instancias Contabo</button>
                <button class="seg-btn" data-crmtab="external" type="button">Apps Externas</button>
                <button class="seg-btn" data-crmtab="proxies" type="button">Proxies ISP</button>
              </div>
              <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <button id="btnCrmRefresh" class="btn btn-sm" type="button">Actualizar</button>
                <button id="btnCrmRunMonitor" class="btn btn-primary btn-sm" type="button">Verificar salud ahora</button>
              </div>
            </div>
            <div id="crmPanelBody" class="panel-body">
              <div class="cell-sub">Cargando módulo CRM &amp; Evolution API...</div>
            </div>
          </div>
        </section>

        <!-- SECCIÓN NÚCLEO Y RELEASES -->
        <section id="sec-core" class="hidden">
          <div id="coreKpiStrip" class="kpi-strip"></div>
          <div class="panel">
            <div class="panel-head">
              <h3 class="panel-title">Releases del núcleo (/home/ara-core/core/releases)</h3>
              <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <button id="btnMigrateAll" class="btn btn-primary btn-sm" type="button">Migrar todas las BD</button>
                <button id="btnCronAll" class="btn btn-sm" type="button">Ejecutar Cron Maestro</button>
                <button id="btnReloadFpm" class="btn btn-sm" type="button">Recargar PHP-FPM</button>
              </div>
            </div>
            <div class="table-wrap">
              <table>
                <thead><tr><th>Release ID</th><th>Versión App / BD</th><th>Detalle / Bundle</th><th>Fecha</th><th>Estado</th><th style="text-align:right;">Acción</th></tr></thead>
                <tbody id="releasesBody"></tbody>
              </table>
            </div>
          </div>
          <div class="panel">
            <div class="panel-head"><h3 class="panel-title">Salida de consola</h3></div>
            <div class="panel-body">
              <pre id="coreConsole" class="console">Listo para ejecutar operaciones sobre el núcleo.</pre>
            </div>
          </div>
        </section>

        <!-- SECCIÓN AUDITORÍA Y LOGS -->
        <section id="sec-audit" class="hidden">
          <div class="panel">
            <div class="toolbar">
              <div class="seg-group">
                <button class="seg-btn active" data-audittab="audit" type="button">Bitácora de auditoría</button>
                <button class="seg-btn" data-audittab="php" type="button">PHP Error Log</button>
                <button class="seg-btn" data-audittab="cron" type="button">Cron Log</button>
              </div>
              <button id="btnReloadAudit" class="btn btn-sm" type="button">Recargar</button>
            </div>
            <div id="auditTableWrap" class="table-wrap">
              <table>
                <thead><tr><th>Fecha</th><th>Usuario</th><th>Acción</th><th>Objetivo</th><th>Detalle</th><th>IP</th></tr></thead>
                <tbody id="auditBody"></tbody>
              </table>
            </div>
            <div id="logConsoleWrap" class="panel-body hidden">
              <pre id="logViewer" class="console"></pre>
            </div>
          </div>
        </section>

        <!-- SECCIÓN SEGURIDAD -->
        <section id="sec-security" class="hidden">
          <div class="form-grid-2" style="max-width:960px;align-items:start;">
            <form id="secPassForm" class="panel">
              <div class="panel-head"><h3 class="panel-title">Cambiar contraseña</h3></div>
              <div class="panel-body">
                <div class="field"><label>Contraseña actual</label><input id="secCurPass" class="input" type="password" required></div>
                <div class="field"><label>Nueva contraseña (mín. 8 caracteres)</label><input id="secNewPass" class="input" type="password" minlength="8" required></div>
                <div class="field"><label>Confirmar nueva contraseña</label><input id="secConfPass" class="input" type="password" minlength="8" required></div>
                <button class="btn btn-primary btn-sm" type="submit">Actualizar contraseña</button>
              </div>
            </form>

            <div class="panel">
              <div class="panel-head">
                <h3 class="panel-title">Verificación en dos pasos (2FA TOTP)</h3>
                <span id="totpStatusText"></span>
              </div>
              <div class="panel-body">
                <div id="totpEnableBlock">
                  <p class="cell-sub" style="margin:0 0 12px;">Compatible con Google Authenticator, Authy o 1Password (RFC 6238).</p>
                  <button id="btnTotpGenerate" class="btn btn-sm" type="button">Generar clave 2FA</button>
                  <div id="totpSetupResult" class="hidden" style="margin-top:14px;">
                    <div class="field">
                      <label>Clave secreta (ingresa manualmente en tu app)</label>
                      <div id="totpSecretOut" class="mono" style="padding:8px 10px;background:var(--surface-muted);border:1px solid var(--border);border-radius:6px;user-select:all;"></div>
                    </div>
                    <div class="field">
                      <label>URI otpauth</label>
                      <div id="totpUriOut" class="mono" style="padding:8px 10px;background:var(--surface-muted);border:1px solid var(--border);border-radius:6px;word-break:break-all;font-size:11px;user-select:all;"></div>
                    </div>
                    <form id="totpVerifyForm">
                      <div class="field"><label>Código de 6 dígitos para confirmar</label><input id="totpCodeInput" class="input mono" maxlength="6" inputmode="numeric" required></div>
                      <button class="btn btn-primary btn-sm" type="submit">Activar 2FA</button>
                    </form>
                  </div>
                </div>
                <div id="totpDisableBlock" class="hidden">
                  <form id="totpDisableForm">
                    <p class="cell-sub" style="margin:0 0 10px;">Ingresa tu contraseña actual para desactivar la verificación en dos pasos.</p>
                    <div class="field"><label>Contraseña</label><input id="totpDisablePass" class="input" type="password" required></div>
                    <button class="btn btn-danger btn-sm" type="submit">Desactivar 2FA</button>
                  </form>
                </div>
              </div>
            </div>
          </div>
        </section>
      </main>
    </div>
  </div>

  <!-- DRAWER DETALLE TIENDA -->
  <div id="drawerBackdrop" class="drawer-backdrop hidden">
    <div class="drawer">
      <div class="drawer-head">
        <div>
          <h2 id="drawerTitle">Tienda</h2>
          <div id="drawerDomainSub" class="cell-sub mono"></div>
        </div>
        <button id="btnCloseDrawer" class="btn btn-sm" type="button">Cerrar</button>
      </div>
      <div class="drawer-tabs">
        <button class="drawer-tab active" data-dtab="overview" type="button">Resumen</button>
        <button class="drawer-tab" data-dtab="billing" type="button">Suscripción</button>
        <button class="drawer-tab" data-dtab="modules" type="button">Módulos y Staff</button>
        <button class="drawer-tab" data-dtab="crm" type="button">CRM / WhatsApp</button>
        <button class="drawer-tab" data-dtab="ops" type="button">Operaciones</button>
      </div>
      <div id="drawerBody" class="drawer-body"></div>
    </div>
  </div>

  <!-- MODAL NUEVA TIENDA -->
  <div id="newTenantModal" class="modal-backdrop hidden">
    <form id="newTenantForm" class="modal">
      <div class="modal-head">
        <h3>Aprovisionar nueva tienda en CloudPanel</h3>
        <button id="btnCloseNewTenant" class="btn btn-sm" type="button">Cerrar</button>
      </div>
      <div class="form-grid-2">
        <div class="field"><label>Dominio</label><input id="ntDomain" class="input mono" placeholder="mitienda.com" required></div>
        <div class="field"><label>Usuario Linux (CloudPanel)</label><input id="ntUser" class="input mono" placeholder="mitienda" required></div>
      </div>
      <div class="form-grid-2">
        <div class="field"><label>Nombre comercial</label><input id="ntStoreName" class="input" placeholder="Mi Tienda" required></div>
        <div class="field"><label>Contraseña inicial admin</label><input id="ntAdminPass" class="input" type="password" minlength="6" required></div>
      </div>
      <div class="form-grid-2">
        <div class="field">
          <label>Plan</label>
          <select id="ntPlan" class="select"><option>Básico</option><option>Profesional</option><option>Empresarial</option></select>
        </div>
        <div class="field"><label>Mensualidad ($ USD)</label><input id="ntPrice" class="input num" type="number" step="0.01" min="0" value="0"></div>
      </div>
      <div class="form-grid-2">
        <div class="field"><label>Propietario</label><input id="ntOwner" class="input"></div>
        <div class="field"><label>WhatsApp</label><input id="ntPhone" class="input" placeholder="+58412..."></div>
      </div>
      <div class="modal-foot">
        <button type="button" class="btn btn-sm" onclick="document.getElementById('newTenantModal').classList.add('hidden')">Cancelar</button>
        <button id="ntSubmit" type="submit" class="btn btn-primary btn-sm">Crear tienda</button>
      </div>
    </form>
  </div>

  <!-- MODAL QR EVOLUTION API -->
  <div id="crmQrModal" class="modal-backdrop hidden">
    <div class="modal" style="max-width:400px;text-align:center;">
      <div class="modal-head">
        <h3 id="crmQrTitle">Vincular WhatsApp (QR)</h3>
        <button id="btnCloseQrModal" class="btn btn-sm" type="button">Cerrar</button>
      </div>
      <div id="crmQrBody" style="padding:8px 0;"></div>
      <div class="modal-foot" style="justify-content:center;">
        <button id="btnRefreshQrModal" class="btn btn-primary btn-sm" type="button">Actualizar QR</button>
      </div>
    </div>
  </div>

  <!-- MODAL SNIPPETS / GUÍA APPS EXTERNAS -->
  <div id="crmSnippetModal" class="modal-backdrop hidden">
    <div class="modal" style="max-width:680px;max-height:88vh;overflow-y:auto;">
      <div class="modal-head">
        <h3 id="crmSnippetTitle">Integración API — App Externa</h3>
        <button id="btnCloseSnippetModal" class="btn btn-sm" type="button">Cerrar</button>
      </div>
      <div id="crmSnippetBody"></div>
    </div>
  </div>

  <div id="toastStack" class="toast-stack"></div>

  <script>
    window.__SA_BOOT__ = {
      authenticated: <?= $initialAuth ? 'true' : 'false' ?>,
      csrfToken: <?= json_encode($initialCsrf) ?>,
      username: <?= json_encode($initialUser) ?>,
      totpEnabled: <?= $totpEnabled ? 'true' : 'false' ?>
    };
  </script>
  <script src="assets/app.js?v=<?= $jsVer ?>"></script>
</body>
</html>
