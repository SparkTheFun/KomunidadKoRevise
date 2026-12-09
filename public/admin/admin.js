const authApi = '../api/admin-auth.php';
const applicationsApi = '../api/admin-applications.php';
const googleOAuthApi = '../api/google-oauth.php';
const loginPanel = document.querySelector('#admin-login-panel');
const otpPanel = document.querySelector('#admin-otp-panel');
const dashboard = document.querySelector('#admin-dashboard');
const messageBox = document.querySelector('#admin-message');
const resendButton = document.querySelector('#admin-resend-code');
const loadMoreButton = document.querySelector('#load-more-applications');
let csrfToken = '';
let resendTimer = null;
let currentApplicationPage = 0;

async function requestJson(url, options = {}) {
  const response = await fetch(url, {
    credentials: 'same-origin',
    cache: 'no-store',
    ...options,
  });
  const contentType = response.headers.get('content-type') || '';
  if (!contentType.toLowerCase().includes('application/json')) {
    throw new Error('The server did not return JSON. Check that Apache is serving the KomunidadKo API.');
  }

  const payload = await response.json();
  return { response, payload };
}

function showMessage(message) {
  messageBox.textContent = message;
  messageBox.hidden = !message;
  if (message) messageBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
}

function showPanel(panel) {
  loginPanel.hidden = panel !== 'login';
  otpPanel.hidden = panel !== 'otp';
  dashboard.hidden = panel !== 'dashboard';
}

function startResendTimer(seconds) {
  if (resendTimer) window.clearInterval(resendTimer);
  let remaining = Math.max(0, Number(seconds) || 0);
  const update = () => {
    resendButton.disabled = remaining > 0;
    resendButton.textContent = remaining > 0
      ? `Send a new code in ${remaining}s`
      : 'Send a new code';
    if (remaining === 0 && resendTimer) {
      window.clearInterval(resendTimer);
      resendTimer = null;
    }
    remaining = Math.max(0, remaining - 1);
  };
  update();
  if (remaining > 0) resendTimer = window.setInterval(update, 1000);
}

async function updateGoogleSignIn() {
  const link = document.querySelector('#admin-google-signin');
  const divider = document.querySelector('#admin-google-divider');
  try {
    const { response, payload } = await requestJson(`${googleOAuthApi}?action=status&role=admin`, {
      headers: { Accept: 'application/json' },
    });
    if (!response.ok) throw new Error(payload.error || 'Google sign-in status could not be loaded.');
    link.hidden = payload.enabled !== true;
    divider.hidden = payload.enabled !== true;
  } catch (error) {
    showMessage('Google sign-in is unavailable right now. You can still sign in with your admin email and password.');
  }
}

async function loadApplications(append = false) {
  const list = document.querySelector('#applications-list');
  const page = append ? currentApplicationPage + 1 : 1;
  if (!append) {
    loadMoreButton.hidden = true;
    list.replaceChildren(makeElement('p', 'queue-empty', 'Loading registrations…'));
  }
  loadMoreButton.disabled = true;
  try {
    const { response, payload } = await requestJson(`${applicationsApi}?action=list&page=${page}`, {
      headers: { Accept: 'application/json' },
    });
    if (!response.ok) throw new Error(payload.error || 'Could not load registration applications.');
    renderApplications(Array.isArray(payload.applications) ? payload.applications : [], append);
    currentApplicationPage = page;
    loadMoreButton.hidden = payload.has_more !== true;
  } catch (error) {
    if (append) {
      showMessage(error.message);
    } else {
      list.replaceChildren(makeElement('p', 'queue-empty', error.message));
    }
    loadMoreButton.hidden = append ? false : true;
  } finally {
    loadMoreButton.disabled = false;
  }
}

function makeElement(tag, className, text) {
  const element = document.createElement(tag);
  if (className) element.className = className;
  if (text !== undefined) element.textContent = text;
  return element;
}

function addDetail(parent, label, value) {
  const line = makeElement('p');
  const heading = makeElement('strong', '', label);
  const content = makeElement('span', '', value || 'Not provided');
  line.append(heading, content);
  parent.append(line);
}

function formatStatus(status) {
  return String(status || '').replaceAll('_', ' ');
}

function formatDate(value) {
  if (!value) return 'Date unavailable';
  const date = new Date(value);
  return Number.isNaN(date.getTime())
    ? 'Date unavailable'
    : new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' }).format(date);
}

function renderApplications(applications, append = false) {
  const list = document.querySelector('#applications-list');
  const count = document.querySelector('#registration-count');
  if (!append) list.replaceChildren();

  if (applications.length === 0 && !append) {
    count.textContent = '0';
    const empty = makeElement('section', 'queue-empty');
    empty.append(
      makeElement('h2', '', 'No registrations to review'),
      makeElement('p', '', 'New owner submissions will appear here after the owner-registration API is connected.')
    );
    list.append(empty);
    return;
  }

  applications.forEach((batch) => list.append(renderBatch(batch)));
  count.textContent = String(list.querySelectorAll('.application-batch').length);
}

function renderBatch(batch) {
  const card = makeElement('article', 'application-batch');
  const header = makeElement('div', 'application-batch-header');
  const titleGroup = document.createElement('div');
  titleGroup.append(
    makeElement('p', 'application-meta', `Registration ${batch.reference_code} · Submitted ${formatDate(batch.submitted_at)}`),
    makeElement('h2', '', batch.hoa_name || 'Subdivision owner application')
  );
  const status = makeElement('span', 'application-status', formatStatus(batch.status));
  header.append(titleGroup, status);
  card.append(header);

  const applicant = makeElement('div', 'application-applicant');
  addDetail(applicant, 'Applicant', batch.applicant?.name);
  addDetail(applicant, 'Email', batch.applicant?.email);
  addDetail(applicant, 'Phone', batch.applicant?.phone);
  addDetail(applicant, 'Position', formatStatus(batch.applicant_position));
  addDetail(
    applicant,
    'Email verification',
    batch.applicant?.email_verified ? 'Verified' : 'Not verified'
  );
  addDetail(applicant, 'HOA registration', formatStatus(batch.hoa_registration_status));
  card.append(applicant);

  const subdivisions = Array.isArray(batch.subdivisions) ? batch.subdivisions : [];
  subdivisions.forEach((subdivision) => card.append(renderSubdivision(batch, subdivision)));

  if (batch.activation_pending) {
    const resend = makeElement('button', 'admin-button admin-button-secondary', 'Resend activation email');
    resend.type = 'button';
    resend.addEventListener('click', () => resendActivation(batch.id, resend));
    card.append(resend);
  }
  if (subdivisions.length === 0) {
    card.append(makeElement('p', 'review-message', 'This registration has no subdivision records.'));
  }
  return card;
}

function renderSubdivision(batch, subdivision) {
  const section = makeElement('section', 'application-subdivision');
  const header = makeElement('div', 'application-subdivision-header');
  const title = document.createElement('div');
  title.append(
    makeElement('p', 'application-meta', `Application ${subdivision.reference_code}`),
    makeElement('h3', '', subdivision.name)
  );
  header.append(title, makeElement('span', 'application-status', formatStatus(subdivision.status)));
  section.append(header);

  const details = makeElement('div', 'application-subdivision-details');
  const location = subdivision.location || {};
  const hoa = subdivision.hoa || {};
  addDetail(details, 'Address', [
    location.street_address,
    location.barangay,
    location.city,
    location.province,
    location.region,
    location.postal_code,
  ].filter(Boolean).join(', ') || subdivision.address);
  addDetail(details, 'HOA name', hoa.name || batch.hoa_name);
  addDetail(details, 'Applicant role', formatStatus(subdivision.applicant_role));
  addDetail(details, 'DHSUD status', formatStatus(hoa.dhsud_status));
  addDetail(details, 'DHSUD registration no.', hoa.dhsud_number);
  addDetail(details, 'Approximate households', hoa.approximate_households ? String(hoa.approximate_households) : '');
  addDetail(details, 'Description', subdivision.public_description);
  if (subdivision.admin_notes) {
    addDetail(details, 'Previous admin notes', subdivision.admin_notes);
  }
  if (subdivision.duplicate_conflict) {
    addDetail(details, 'Possible duplicate', 'This application was flagged for a possible duplicate.');
  }
  section.append(details);

  const documents = makeElement('div', 'application-documents');
  (subdivision.documents || []).forEach((documentInfo) => {
    const link = makeElement('a', '', `${formatStatus(documentInfo.type)} · ${documentInfo.filename}`);
    link.href = `../api/admin-document.php?id=${encodeURIComponent(documentInfo.id)}`;
    link.target = '_blank';
    link.rel = 'noopener';
    link.setAttribute('aria-label', `Download ${documentInfo.filename}`);
    documents.append(link);
    if (documentInfo.ocr_status && documentInfo.ocr_status !== 'clear') {
      const warning = makeElement(
        'small',
        'review-message',
        `OCR: ${formatStatus(documentInfo.ocr_status)}${documentInfo.ocr_confidence !== null && documentInfo.ocr_confidence !== undefined ? ` (${documentInfo.ocr_confidence}% confidence)` : ''}`
      );
      documents.append(warning);
    }
  });
  if (documents.childElementCount > 0) section.append(documents);
  else section.append(makeElement('p', 'review-message', 'No supporting documents were uploaded.'));

  const isReviewable = ['pending', 'under_review', 'needs_info'].includes(subdivision.status);
  if (isReviewable) {
    const controls = makeElement('div', 'review-controls');
    const label = makeElement('label', '', 'Review notes or message to owner');
    const notes = makeElement('textarea', 'review-notes');
    notes.maxLength = 4000;
    notes.rows = 3;
    notes.setAttribute('aria-label', `Review notes for ${subdivision.name}`);
    controls.append(label, notes);

    const buttons = makeElement('div', 'review-buttons');
    [
      ['under_review', 'Mark reviewing', 'admin-button admin-button-secondary'],
      ['needs_info', 'Request information', 'admin-button admin-button-secondary'],
      ['approved', 'Approve subdivision', 'admin-button review-approve'],
      ['rejected', 'Reject', 'admin-button review-reject'],
    ].forEach(([decision, text, className]) => {
      const button = makeElement('button', className, text);
      button.type = 'button';
      button.addEventListener('click', () => reviewApplication(
        subdivision.id,
        decision,
        notes.value.trim(),
        button
      ));
      buttons.append(button);
    });
    controls.append(buttons);
    section.append(controls);
  }

  return section;
}

async function postAdminAction(payload) {
  return requestJson(applicationsApi, {
    method: 'POST',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-CSRF-Token': csrfToken,
    },
    body: JSON.stringify({ ...payload, csrf_token: csrfToken }),
  });
}

async function reviewApplication(applicationId, decision, notes, button) {
  if (['needs_info', 'rejected'].includes(decision) && notes === '') {
    showMessage('Add a clear message before requesting information or rejecting an application.');
    return;
  }
  if (decision === 'approved' && !window.confirm('Approve this subdivision and email the owner an account activation link?')) {
    return;
  }

  button.disabled = true;
  showMessage('');
  try {
    const { response, payload } = await postAdminAction({
      action: 'review',
      application_id: applicationId,
      decision,
      notes,
    });
    if (payload.state_changed) await loadApplications();
    if (!response.ok) throw new Error(payload.error || 'The review action could not be completed.');
    await loadApplications();
    showMessage(payload.message || 'The review decision was saved.');
  } catch (error) {
    showMessage(error.message);
  } finally {
    button.disabled = false;
  }
}

async function resendActivation(batchId, button) {
  if (!window.confirm('Send a new account activation link to the owner?')) return;
  button.disabled = true;
  showMessage('');
  try {
    const { response, payload } = await postAdminAction({ action: 'resend_activation', batch_id: batchId });
    if (!response.ok) throw new Error(payload.error || 'The activation email could not be sent.');
    await loadApplications();
    showMessage(payload.message);
  } catch (error) {
    showMessage(error.message);
  } finally {
    button.disabled = false;
  }
}

async function showDashboard(admin) {
  document.querySelector('#admin-identity').textContent = `Signed in as ${admin.name} · ${admin.email}`;
  showPanel('dashboard');
  await loadApplications();
}

document.querySelector('#admin-login-form').addEventListener('submit', async (event) => {
  event.preventDefault();
  showMessage('');
  const button = event.currentTarget.querySelector('button[type="submit"]');
  button.disabled = true;
  try {
    const form = new FormData(event.currentTarget);
    const { response, payload } = await requestJson(`${authApi}?action=login`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({
        email: form.get('email'),
        password: form.get('password'),
        csrf_token: csrfToken,
      }),
    });
    csrfToken = payload.csrf_token || csrfToken;
    if (payload.pending) {
      document.querySelector('#otp-description').textContent =
        payload.message || 'Enter the six-digit code sent to your administrator email.';
      showPanel('otp');
      startResendTimer(payload.resend_wait_seconds);
    }
    if (!response.ok) throw new Error(payload.error || 'Sign-in could not be completed.');
    if (payload.pending) {
      document.querySelector('#admin-otp-code').focus();
      return;
    }
    await showDashboard(payload.admin);
  } catch (error) {
    showMessage(error.message);
  } finally {
    button.disabled = false;
  }
});

document.querySelector('#admin-otp-form').addEventListener('submit', async (event) => {
  event.preventDefault();
  showMessage('');
  const button = event.currentTarget.querySelector('button[type="submit"]');
  button.disabled = true;
  try {
    const code = new FormData(event.currentTarget).get('code');
    const { response, payload } = await requestJson(`${authApi}?action=verify`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({ code, csrf_token: csrfToken }),
    });
    if (payload.csrf_token) csrfToken = payload.csrf_token;
    if (!response.ok) throw new Error(payload.error || 'The sign-in code could not be verified.');
    if (resendTimer) window.clearInterval(resendTimer);
    await showDashboard(payload.admin);
  } catch (error) {
    showMessage(error.message);
  } finally {
    button.disabled = false;
  }
});

resendButton.addEventListener('click', async () => {
  resendButton.disabled = true;
  try {
    const { response, payload } = await requestJson(`${authApi}?action=resend`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-CSRF-Token': csrfToken,
      },
      body: JSON.stringify({ csrf_token: csrfToken }),
    });
    if (payload.csrf_token) csrfToken = payload.csrf_token;
    startResendTimer(payload.resend_wait_seconds);
    if (!response.ok) throw new Error(payload.error || 'A new code could not be sent.');
    showMessage(payload.message);
  } catch (error) {
    showMessage(error.message);
    resendButton.disabled = false;
  }
});

document.querySelector('#admin-change-account').addEventListener('click', async () => {
  try {
    const { response, payload } = await requestJson(`${authApi}?action=logout`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
      body: JSON.stringify({ csrf_token: csrfToken }),
    });
    if (!response.ok) throw new Error(payload.error || 'Could not end the sign-in challenge.');
    window.location.reload();
  } catch (error) {
    showMessage(error.message);
  }
});

document.querySelector('#admin-logout').addEventListener('click', async () => {
  try {
    const { response, payload } = await requestJson(`${authApi}?action=logout`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
      body: JSON.stringify({ csrf_token: csrfToken }),
    });
    if (!response.ok) throw new Error(payload.error || 'Could not sign out.');
    window.location.reload();
  } catch (error) {
    showMessage(error.message);
  }
});

document.querySelector('#refresh-applications').addEventListener('click', loadApplications);
loadMoreButton.addEventListener('click', () => loadApplications(true));

async function initializeAdmin() {
  const googleResult = new URLSearchParams(window.location.search).get('google');
  if (googleResult) {
    window.history.replaceState({}, '', `${window.location.pathname}${window.location.hash}`);
  }
  try {
    const { response, payload } = await requestJson(`${authApi}?action=csrf`, {
      headers: { Accept: 'application/json' },
    });
    if (!response.ok) throw new Error(payload.error || 'Could not start the administrator session.');
    csrfToken = payload.csrf_token;
    if (payload.admin) {
      await showDashboard(payload.admin);
    } else if (googleResult === 'otp') {
      document.querySelector('#otp-description').textContent =
        'Google verified your account. Enter the one-time code sent to your administrator email.';
      showPanel('otp');
      startResendTimer(60);
    } else {
      showPanel('login');
    }
    if (googleResult === 'error') {
      showMessage('Google sign-in could not be completed. Try again or use your admin email and password.');
    }
  } catch (error) {
    showMessage(error.message);
  }
  await updateGoogleSignIn();
}

initializeAdmin();
