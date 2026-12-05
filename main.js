/* ===== INSECT WEB ===== */

const navToggle = document.querySelector('.navbar-toggle');
const navLinks = document.querySelector('.navbar-links');
const skipLink = document.querySelector('.skip-link');
if (skipLink && document.activeElement === skipLink) skipLink.blur();
if (navToggle && navLinks) {
  navToggle.addEventListener('click', () => {
    const isOpen = navLinks.classList.toggle('open');
    navToggle.setAttribute('aria-expanded', String(isOpen));
  });
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && navLinks.classList.contains('open')) {
      navLinks.classList.remove('open');
      navToggle.setAttribute('aria-expanded', 'false');
      navToggle.focus();
    }
  });
  navLinks.addEventListener('click', event => {
    if (!event.target.closest('a, button')) return;
    navLinks.classList.remove('open');
    navToggle.setAttribute('aria-expanded', 'false');
  });
}

const currentPage = location.pathname.split('/').pop() || 'index.html';
document.querySelectorAll('.navbar-links a').forEach(link => {
  if (link.getAttribute('href') === currentPage) link.classList.add('active');
});

async function parseApiResponse(response, endpoint) {
  const responseText = await response.text();
  try {
    return JSON.parse(responseText);
  } catch (error) {
    if (/^\s*<\?php\b/i.test(responseText)) {
      throw new Error(
        'Server mengirim kode sumber PHP, bukan JSON. Jalankan Apache di XAMPP dan buka '
        + 'http://localhost/insect-web/ (jangan gunakan Live Server atau file://).'
      );
    }
    throw new Error(
      `Respons ${endpoint} bukan JSON yang valid (HTTP ${response.status}). `
      + 'Pastikan Apache/PHP aktif dan URL aplikasi dibuka melalui localhost.'
    );
  }
}

let accountCsrfToken = '';
let accountUser = null;
let authPreviousFocus = null;
const accountNav = document.querySelector('.navbar-links');
if (accountNav) {
  const accountItem = document.createElement('li');
  accountItem.innerHTML = '<button class="account-trigger" type="button" id="account-trigger">Masuk</button>';
  accountNav.appendChild(accountItem);
}

const authDialog = document.createElement('div');
authDialog.className = 'auth-backdrop';
authDialog.id = 'auth-dialog';
authDialog.hidden = true;
authDialog.innerHTML = `
  <section class="auth-card" role="dialog" aria-modal="true" aria-labelledby="auth-title">
    <button class="auth-close" type="button" aria-label="Tutup">×</button>
    <div class="auth-mark">✦</div>
    <p class="eyebrow">RUANG EKSPLORASI PRIBADI</p>
    <h2 id="auth-title">Selamat datang</h2>
    <p class="auth-intro">Masuk untuk menyimpan temuan dan melihat riwayat identifikasimu.</p>
    <div class="auth-tabs" role="tablist">
      <button type="button" class="auth-tab active" data-auth-mode="login">Masuk</button>
      <button type="button" class="auth-tab" data-auth-mode="register">Daftar</button>
    </div>
    <form id="auth-form">
      <label for="auth-username">Username</label>
      <input id="auth-username" name="username" autocomplete="username" minlength="3" maxlength="32" required>
      <label for="auth-password">Password</label>
      <input id="auth-password" name="password" type="password" autocomplete="current-password" minlength="8" maxlength="72" required>
      <p class="auth-hint">Gunakan 8–72 karakter. Password disimpan aman dengan hash.</p>
      <p class="auth-error" id="auth-error" role="alert"></p>
      <button class="btn btn-primary auth-submit" type="submit">Masuk ke akun <span>→</span></button>
    </form>
    <button class="auth-logout" type="button" id="auth-logout" hidden>Keluar dari akun</button>
    <p class="auth-guest-note">Kamu tetap bisa mencoba identifikasi tanpa masuk. Hasil tamu tidak disimpan.</p>
  </section>`;
document.body.appendChild(authDialog);
let authMode = 'login';

function renderAccountTrigger() {
  const trigger = document.getElementById('account-trigger');
  if (!trigger) return;
  trigger.textContent = accountUser ? `◉ ${accountUser}` : 'Masuk';
  trigger.classList.toggle('is-signed-in', Boolean(accountUser));
}

function setAuthMode(mode) {
  authMode = mode;
  document.querySelector('.auth-tabs').hidden = Boolean(accountUser);
  document.querySelectorAll('.auth-tab').forEach(tab => {
    const active = tab.dataset.authMode === mode;
    tab.classList.toggle('active', active);
    tab.setAttribute('aria-selected', String(active));
  });
  document.getElementById('auth-title').textContent = accountUser
    ? `Hai, ${accountUser}`
    : mode === 'login' ? 'Selamat datang' : 'Buat akun baru';
  document.querySelector('#auth-form button[type="submit"]').innerHTML =
    mode === 'login' ? 'Masuk ke akun <span>→</span>' : 'Buat akun <span>→</span>';
  document.getElementById('auth-form').hidden = Boolean(accountUser);
  document.getElementById('auth-logout').hidden = !accountUser;
}

async function loadAccount() {
  const response = await fetch('api/account.php', { credentials: 'same-origin' });
  const result = await parseApiResponse(response, 'status akun');
  if (!response.ok) throw new Error(result.error || 'Status akun tidak dapat dimuat.');
  accountCsrfToken = result.csrf_token;
  accountUser = result.logged_in ? result.username : null;
  renderAccountTrigger();
}

function openAuthDialog() {
  authPreviousFocus = document.activeElement;
  setAuthMode('login');
  document.getElementById('auth-error').textContent = '';
  authDialog.hidden = false;
  document.body.classList.add('auth-open');
  (accountUser ? document.getElementById('auth-logout') : document.getElementById('auth-username')).focus();
}

function closeAuthDialog() {
  authDialog.hidden = true;
  document.body.classList.remove('auth-open');
  if (authPreviousFocus && typeof authPreviousFocus.focus === 'function') {
    authPreviousFocus.focus();
  }
}

async function postAccount(payload) {
  const response = await fetch('api/account.php', {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ ...payload, csrf_token: accountCsrfToken })
  });
  const result = await parseApiResponse(response, 'akun');
  if (!response.ok) throw new Error(result.error || 'Permintaan akun gagal.');
  accountCsrfToken = result.csrf_token || accountCsrfToken;
  return result;
}

function playLoginFlight() {
  const flight = document.createElement('div');
  flight.className = 'login-flight';
  flight.setAttribute('aria-hidden', 'true');
  flight.textContent = '🦋';
  document.body.appendChild(flight);
  window.setTimeout(() => location.assign('dashboard.html'), 1150);
}

document.getElementById('account-trigger')?.addEventListener('click', openAuthDialog);
authDialog.querySelector('.auth-close').addEventListener('click', closeAuthDialog);
authDialog.addEventListener('click', event => {
  if (event.target === authDialog) closeAuthDialog();
});
document.addEventListener('keydown', event => {
  if (authDialog.hidden) return;
  if (event.key === 'Escape') {
    closeAuthDialog();
    return;
  }
  if (event.key !== 'Tab') return;
  const focusable = [...authDialog.querySelectorAll('button:not([hidden]):not([disabled]), input:not([hidden]):not([disabled])')]
    .filter(element => element.offsetParent !== null);
  if (!focusable.length) return;
  const first = focusable[0];
  const last = focusable[focusable.length - 1];
  if (event.shiftKey && document.activeElement === first) {
    event.preventDefault();
    last.focus();
  } else if (!event.shiftKey && document.activeElement === last) {
    event.preventDefault();
    first.focus();
  }
});
authDialog.querySelectorAll('[data-auth-mode]').forEach(tab => {
  tab.addEventListener('click', () => setAuthMode(tab.dataset.authMode));
});
document.getElementById('auth-form').addEventListener('submit', async event => {
  event.preventDefault();
  const form = event.currentTarget;
  const submit = form.querySelector('button[type="submit"]');
  const errorEl = document.getElementById('auth-error');
  submit.disabled = true;
  errorEl.textContent = '';
  try {
    const result = await postAccount({
      action: authMode,
      username: form.elements.username.value.trim(),
      password: form.elements.password.value
    });
    accountUser = result.username;
    renderAccountTrigger();
    closeAuthDialog();
    form.reset();
    playLoginFlight();
  } catch (error) {
    errorEl.textContent = error.message || 'Permintaan akun gagal.';
  } finally {
    submit.disabled = false;
  }
});
document.getElementById('auth-logout').addEventListener('click', async () => {
  try {
    await postAccount({ action: 'logout' });
    accountUser = null;
    renderAccountTrigger();
    closeAuthDialog();
    if (currentPage === 'dashboard.html') location.reload();
  } catch (error) {
    document.getElementById('auth-error').textContent = error.message || 'Tidak dapat keluar.';
  }
});
loadAccount().catch(error => console.warn('Account state could not be loaded:', error));

const TAXONOMIC_RANKS_ID = {
  class: 'Kelas',
  family: 'Famili',
  form: 'Bentuk',
  genus: 'Genus',
  kingdom: 'Kerajaan',
  model_category: 'Kategori visual model',
  order: 'Ordo',
  phylum: 'Filum',
  suborder: 'Subordo',
  subspecies: 'Subspesies',
  subfamily: 'Subfamili',
  superfamily: 'Superfamili',
  species: 'Spesies',
  tribe: 'Tribus',
  variety: 'Varietas',
  complex: 'Kompleks spesies'
};

function getTaxonomicRankLabel(rank) {
  if (!rank) return 'Kategori model';
  return TAXONOMIC_RANKS_ID[String(rank).toLowerCase()] || `Kelompok (${rank})`;
}

async function identifyPhoto(file) {
  if (location.protocol === 'file:') {
    throw new Error(
      'Backend PHP tidak berjalan saat halaman dibuka langsung. Jalankan Apache dan buka '
      + 'http://localhost/insect-web/identifikasi.html (atau gunakan alamat HTTPS).'
    );
  }
  const body = new FormData();
  body.append('image', file, file.name || 'insect.jpg');

  let response;
  try {
    response = await fetch('api/gemini_identify.php', { method: 'POST', body });
  } catch (error) {
    throw new Error('Koneksi internet atau server gagal. Periksa jaringan dan pastikan Apache dapat terhubung ke Gemini.');
  }
  const result = await parseApiResponse(response, 'identifikasi');
  if (!response.ok) {
    throw new Error(result.error || 'Identifikasi gagal. Silakan coba lagi.');
  }
  return result;
}

async function testGeminiConnection() {
  let response;
  try {
    response = await fetch('api/gemini_test.php');
  } catch (error) {
    throw new Error('Tidak dapat terhubung ke server. Periksa koneksi internet dan Apache.');
  }
  const result = await parseApiResponse(response, 'pengujian Gemini');
  if (!response.ok) {
    throw new Error(result.error || 'Koneksi Gemini gagal.');
  }
  return result;
}

async function getDashboardData() {
  const response = await fetch('api/history.php', { credentials: 'same-origin' });
  const result = await parseApiResponse(response, 'riwayat');
  if (!response.ok) {
    throw new Error(result.error || 'Tidak dapat memuat riwayat.');
  }
  return result;
}

function renderHasil(data, container) {
  container.replaceChildren();

  const wrapper = document.createElement('div');
  wrapper.className = 'hasil-wrapper';

  if (data.photo_path) {
    const photo = document.createElement('div');
    photo.className = 'hasil-foto';
    const image = document.createElement('img');
    image.src = data.photo_path;
    image.alt = data.common_name || data.scientific_name;
    photo.appendChild(image);
    wrapper.appendChild(photo);
  }

  const info = document.createElement('div');
  info.className = 'hasil-info';
  const name = document.createElement('h2');
  name.className = 'hasil-nama';
  name.textContent = data.common_name || data.scientific_name;
  info.appendChild(name);

  const scientificName = document.createElement('div');
  scientificName.className = 'hasil-ilmiah';
  scientificName.textContent = `Nama latin: ${data.scientific_name || ''}`;
  info.appendChild(scientificName);

  if (data.model_name) {
    const modelName = document.createElement('p');
    modelName.className = 'hasil-value';
    modelName.textContent = `Dianalisis dengan Gemini: ${data.model_name}`;
    info.appendChild(modelName);
  }

  [
    ['Deskripsi singkat', data.description],
    ['Makanan', data.food_info],
    ['Habitat', data.habitat],
    ['Ciri-ciri fisik', data.physical_traits],
    ['Peran dalam ekosistem', data.ecosystem_role]
  ].forEach(([label, value]) => {
    const item = document.createElement('section');
    item.className = 'hasil-item';
    const title = document.createElement('div');
    title.className = 'hasil-label';
    title.textContent = label;
    const detail = document.createElement('p');
    detail.className = 'hasil-value';
    detail.textContent = value || 'Belum diketahui.';
    item.append(title, detail);
    info.appendChild(item);
  });

  if (Number.isFinite(Number(data.confidence))) {
    const confidence = document.createElement('p');
    confidence.className = 'hasil-value';
    confidence.textContent = `Keyakinan model: ${Math.round(Number(data.confidence) * 100)}% — hasil AI dapat keliru.`;
    info.appendChild(confidence);
  }

  wrapper.appendChild(info);
  container.appendChild(wrapper);
}

function compressImage(file) {
  return new Promise((resolve, reject) => {
    const image = new Image();
    const objectUrl = URL.createObjectURL(file);
    image.onload = () => {
      URL.revokeObjectURL(objectUrl);
      const maxSide = 1024;
      const scale = Math.min(1, maxSide / Math.max(image.naturalWidth, image.naturalHeight));
      const canvas = document.createElement('canvas');
      canvas.width = Math.round(image.naturalWidth * scale);
      canvas.height = Math.round(image.naturalHeight * scale);
      const context = canvas.getContext('2d');
      if (!context) {
        reject(new Error('Browser tidak dapat memproses foto.'));
        return;
      }
      context.drawImage(image, 0, 0, canvas.width, canvas.height);
      canvas.toBlob(blob => {
        if (!blob) {
          reject(new Error('Foto tidak dapat dikompres.'));
          return;
        }
        resolve(new File([blob], 'foto-serangga.jpg', { type: 'image/jpeg' }));
      }, 'image/jpeg', 0.84);
    };
    image.onerror = () => {
      URL.revokeObjectURL(objectUrl);
      reject(new Error('File gambar tidak dapat dibuka.'));
    };
    image.src = objectUrl;
  });
}

let stream = null;

async function startCamera(videoEl) {
  if (!window.isSecureContext) {
    throw new Error('Akses kamera memerlukan HTTPS. Gunakan localhost saat pengembangan atau buka situs melalui HTTPS di HP.');
  }
  if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
    throw new Error('Browser tidak mendukung kamera. Buka situs melalui localhost atau HTTPS.');
  }
  stopCamera(videoEl);
  try {
    stream = await navigator.mediaDevices.getUserMedia({
      video: { facingMode: { ideal: 'environment' } },
      audio: false
    });
  } catch (error) {
    if (error && error.name === 'NotAllowedError') {
      throw new Error('Izin kamera ditolak. Izinkan akses kamera di pengaturan browser lalu coba lagi.');
    }
    if (error && error.name === 'NotFoundError') {
      throw new Error('Kamera tidak ditemukan pada perangkat ini.');
    }
    throw new Error('Kamera tidak dapat dibuka. Periksa izin kamera dan pastikan kamera tidak dipakai aplikasi lain.');
  }
  videoEl.srcObject = stream;
  try {
    await videoEl.play();
  } catch (e) {
    stopCamera(videoEl);
    throw new Error('Kamera tidak dapat dijalankan. Periksa izin kamera browser.');
  }
}

function stopCamera(videoEl) {
  if (stream) {
    stream.getTracks().forEach(track => track.stop());
    stream = null;
  }
  if (videoEl) videoEl.srcObject = null;
}

function captureFrame(videoEl, canvasEl) {
  if (!videoEl.videoWidth || !videoEl.videoHeight) {
    throw new Error('Kamera belum siap. Tunggu beberapa saat lalu coba lagi.');
  }
  const maxSide = 1024;
  const scale = Math.min(1, maxSide / Math.max(videoEl.videoWidth, videoEl.videoHeight));
  canvasEl.width = Math.round(videoEl.videoWidth * scale);
  canvasEl.height = Math.round(videoEl.videoHeight * scale);
  const context = canvasEl.getContext('2d');
  if (!context) throw new Error('Tidak dapat memproses foto di browser ini.');
  context.drawImage(videoEl, 0, 0, canvasEl.width, canvasEl.height);
  return new Promise((resolve, reject) => {
    canvasEl.toBlob(blob => {
      if (!blob) {
        reject(new Error('Foto kamera tidak dapat dikompres.'));
        return;
      }
      resolve(new File([blob], 'foto-serangga.jpg', { type: 'image/jpeg' }));
    }, 'image/jpeg', 0.84);
  });
}

function escapeHtml(value) {
  return String(value == null ? '' : value).replace(/[&<>"']/g, character => ({
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#39;'
  }[character]));
}

window.InsectApp = {
  openAuthDialog,
  getAccount: () => accountUser,
  identifyPhoto,
  testGeminiConnection,
  getDashboardData,
  getTaxonomicRankLabel,
  renderHasil,
  compressImage,
  startCamera,
  stopCamera,
  captureFrame,
  escapeHtml
};

if ('IntersectionObserver' in window) {
  const revealItems = document.querySelectorAll('[data-reveal]');
  if (revealItems.length) {
    document.documentElement.classList.add('motion-ready');
    const revealObserver = new IntersectionObserver(entries => {
      entries.forEach(entry => {
        if (!entry.isIntersecting) return;
        entry.target.classList.add('is-visible');
        revealObserver.unobserve(entry.target);
      });
    }, { threshold: 0.12, rootMargin: '0px 0px -24px 0px' });

    revealItems.forEach((element, index) => {
      element.style.setProperty('--reveal-delay', `${(index % 5) * 75}ms`);
      revealObserver.observe(element);
    });
  }
}
