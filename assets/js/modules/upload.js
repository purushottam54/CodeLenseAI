/**
 * CodeLens AI — Module 1: Project Upload & Ingestion Controller
 *
 * ES Module handling ZIP drag-and-drop, real XHR upload progress,
 * GitHub branch fetching & shallow clone imports, and project deletion.
 */

export function init() {
  const root = document.getElementById('upload-module-root');
  if (!root) return;

  // ── Elements ──────────────────────────────────────────────────
  const nameInput         = document.getElementById('project-name-input');
  const nameCounter       = document.getElementById('name-char-counter');
  const toggleZip         = document.getElementById('toggle-mode-zip');
  const toggleGitHub      = document.getElementById('toggle-mode-github');
  const panelZip          = document.getElementById('panel-zip');
  const panelGitHub       = document.getElementById('panel-github');

  // ZIP elements
  const dropzone          = document.getElementById('zip-dropzone');
  const fileInput         = document.getElementById('zip-file-input');
  const fileDetails       = document.getElementById('zip-file-details');
  const fileNameDisplay   = document.getElementById('selected-file-name');
  const fileSizeDisplay   = document.getElementById('selected-file-size');
  const btnRemoveZip      = document.getElementById('btn-remove-zip');

  // GitHub elements
  const githubUrlInput    = document.getElementById('github-url-input');
  const btnFetchBranches  = document.getElementById('btn-fetch-branches');
  const branchWrapper     = document.getElementById('branch-selection-wrapper');
  const branchSelect      = document.getElementById('github-branch-select');
  const fetchBranchesIcon = document.getElementById('fetch-branches-icon');

  // Action & Progress elements
  const btnCreate         = document.getElementById('btn-create-project');
  const btnCreateLabel    = document.getElementById('btn-create-label');
  const btnSpinner        = document.getElementById('btn-spinner');
  const progressContainer = document.getElementById('progress-container');
  const progressTitle     = document.getElementById('progress-status-title');
  const progressPercent   = document.getElementById('progress-percent');
  const progressBarInner  = document.getElementById('import-progress-inner');

  // Error Card
  const errorCard         = document.getElementById('error-card');
  const errorMessageText  = document.getElementById('error-message-text');
  const btnTryAgain       = document.getElementById('btn-try-again');

  // Delete Modal
  const modalProjectName  = document.getElementById('delete-modal-project-name');
  const btnConfirmDelete  = document.getElementById('btn-confirm-delete');

  // ── State ────────────────────────────────────────────────────
  let currentMode = 'zip'; // 'zip' | 'github'
  let selectedZipFile = null;
  let isFetchingBranches = false;
  let isSubmitting = false;
  let projectToDeleteId = null;

  const MAX_SIZE_BYTES = 100 * 1024 * 1024; // 100 MB
  const GITHUB_REGEX = /^https:\/\/github\.com\/[a-zA-Z0-9_.-]+\/[a-zA-Z0-9_.-]+(?:\.git)?$/;

  // ── Helper: CSRF Token & Safe JSON Parse ─────────────────────
  function getCsrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
  }

  function parseJsonSafe(text, status) {
    try {
      return JSON.parse(text);
    } catch {
      throw new Error(`The server returned an unexpected response (HTTP ${status}). Check storage/logs/php-error.log`);
    }
  }

  // ── Name Input & Char Counter ────────────────────────────────
  nameInput?.addEventListener('input', () => {
    const val = nameInput.value;
    if (nameCounter) {
      nameCounter.textContent = `${val.length} / 60`;
    }
    validateForm();
  });

  // ── Segmented Mode Switching ─────────────────────────────────
  toggleZip?.addEventListener('click', () => switchMode('zip'));
  toggleGitHub?.addEventListener('click', () => switchMode('github'));

  function switchMode(mode) {
    if (isSubmitting) return;
    currentMode = mode;

    if (mode === 'zip') {
      toggleZip.classList.add('neu-tab--active', 'active');
      toggleZip.setAttribute('aria-selected', 'true');
      toggleGitHub.classList.remove('neu-tab--active', 'active');
      toggleGitHub.setAttribute('aria-selected', 'false');

      panelZip.classList.remove('hidden');
      panelGitHub.classList.add('hidden');
    } else {
      toggleGitHub.classList.add('neu-tab--active', 'active');
      toggleGitHub.setAttribute('aria-selected', 'true');
      toggleZip.classList.remove('neu-tab--active', 'active');
      toggleZip.setAttribute('aria-selected', 'false');

      panelGitHub.classList.remove('hidden');
      panelZip.classList.add('hidden');
    }

    clearError();
    validateForm();
  }

  // ── Form Validation ──────────────────────────────────────────
  function validateForm() {
    if (isSubmitting) {
      btnCreate.disabled = true;
      return;
    }

    const nameVal = nameInput ? nameInput.value.trim() : '';
    const isNameValid = nameVal.length >= 3 && nameVal.length <= 60;

    let isSourceValid = false;
    if (currentMode === 'zip') {
      isSourceValid = selectedZipFile !== null;
    } else if (currentMode === 'github') {
      const url = githubUrlInput ? githubUrlInput.value.trim() : '';
      const branch = branchSelect ? branchSelect.value : '';
      isSourceValid = GITHUB_REGEX.test(url) && branch !== '' && branch !== null;
    }

    btnCreate.disabled = !(isNameValid && isSourceValid);
  }

  // ── Mode 1: ZIP Drag & Drop ──────────────────────────────────
  if (dropzone && fileInput) {
    dropzone.addEventListener('click', () => fileInput.click());

    dropzone.addEventListener('keydown', (e) => {
      if (e.key === 'Enter' || e.key === ' ') {
        e.preventDefault();
        fileInput.click();
      }
    });

    ['dragenter', 'dragover'].forEach(evt => {
      dropzone.addEventListener(evt, (e) => {
        e.preventDefault();
        e.stopPropagation();
        dropzone.classList.add('is-dragover');
      });
    });

    ['dragleave', 'dragend', 'drop'].forEach(evt => {
      dropzone.addEventListener(evt, (e) => {
        e.preventDefault();
        e.stopPropagation();
        dropzone.classList.remove('is-dragover');
      });
    });

    dropzone.addEventListener('drop', (e) => {
      const files = e.dataTransfer?.files;
      if (files && files.length > 0) {
        handleZipFileSelection(files[0]);
      }
    });

    fileInput.addEventListener('change', () => {
      if (fileInput.files && fileInput.files.length > 0) {
        handleZipFileSelection(fileInput.files[0]);
      }
    });

    btnRemoveZip?.addEventListener('click', () => {
      selectedZipFile = null;
      if (fileInput) fileInput.value = '';
      if (fileDetails) fileDetails.classList.add('hidden');
      if (dropzone) dropzone.classList.remove('hidden');
      validateForm();
    });
  }

  function handleZipFileSelection(file) {
    clearError();

    // Check extension
    const name = file.name || '';
    if (!name.toLowerCase().endsWith('.zip')) {
      showError('Invalid file type. Please upload a .zip archive.');
      return;
    }

    // Check size limit
    if (file.size > MAX_SIZE_BYTES) {
      showError(`File is too large (${(file.size / (1024 * 1024)).toFixed(1)} MB). Maximum limit is 100 MB.`);
      return;
    }

    selectedZipFile = file;

    // Auto-populate project name if empty
    if (nameInput && nameInput.value.trim() === '') {
      const baseName = name.replace(/\.zip$/i, '').replace(/[-_]+/g, ' ').trim();
      const cleanName = baseName.substring(0, 60);
      if (cleanName.length >= 3) {
        nameInput.value = cleanName;
        if (nameCounter) nameCounter.textContent = `${cleanName.length} / 60`;
      }
    }

    // Update UI
    if (fileNameDisplay) fileNameDisplay.textContent = file.name;
    if (fileSizeDisplay) fileSizeDisplay.textContent = formatBytes(file.size);
    if (dropzone) dropzone.classList.add('hidden');
    if (fileDetails) fileDetails.classList.remove('hidden');

    validateForm();
  }

  // ── Mode 2: GitHub Branch Fetching ───────────────────────────
  githubUrlInput?.addEventListener('input', () => {
    // If URL changes, reset branch list
    if (branchWrapper && !branchWrapper.classList.contains('hidden')) {
      branchWrapper.classList.add('hidden');
      if (branchSelect) branchSelect.innerHTML = '<option value="" disabled selected>Select a branch...</option>';
    }
    clearError();
    validateForm();
  });

  btnFetchBranches?.addEventListener('click', async () => {
    const url = githubUrlInput ? githubUrlInput.value.trim() : '';

    if (!url) {
      showError('Please enter a GitHub repository URL.');
      return;
    }

    if (!GITHUB_REGEX.test(url)) {
      showError('Please enter a valid GitHub URL (e.g. https://github.com/owner/repository).');
      return;
    }

    clearError();
    setBranchFetchingState(true);

    try {
      const res = await fetch('api/github-branches.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-CSRF-TOKEN': getCsrfToken(),
        },
        body: JSON.stringify({
          url: url,
          _csrf_token: getCsrfToken(),
        }),
      });

      const text = await res.text();
      const data = parseJsonSafe(text, res.status);

      if (!res.ok || !data.ok) {
        throw new Error(data.error || `Failed to fetch repository branches (HTTP ${res.status}).`);
      }

      // Populate branches select
      const branches = data.data.branches || [];
      const defaultBranch = data.data.default || 'main';

      if (branchSelect) {
        branchSelect.innerHTML = '';
        branches.forEach(b => {
          const opt = document.createElement('option');
          opt.value = b;
          opt.textContent = (b === defaultBranch) ? `${b} (default)` : b;
          if (b === defaultBranch) opt.selected = true;
          branchSelect.appendChild(opt);
        });
      }

      if (branchWrapper) branchWrapper.classList.remove('hidden');

      // Auto-suggest project name from repository
      if (nameInput && nameInput.value.trim() === '') {
        const repoName = url.split('/').pop().replace(/\.git$/i, '');
        if (repoName.length >= 3) {
          nameInput.value = repoName.substring(0, 60);
          if (nameCounter) nameCounter.textContent = `${nameInput.value.length} / 60`;
        }
      }

      window.CodeLens?.showToast(`Found ${branches.length} branch(es) on repository`, 'info');
      validateForm();

    } catch (err) {
      showError(err.message);
    } finally {
      setBranchFetchingState(false);
    }
  });

  branchSelect?.addEventListener('change', () => {
    validateForm();
  });

  function setBranchFetchingState(loading) {
    isFetchingBranches = loading;
    if (btnFetchBranches) btnFetchBranches.disabled = loading;
    if (fetchBranchesIcon) fetchBranchesIcon.textContent = loading ? '⏳' : '🌿';
  }

  // ── Primary Action: Create Project (ZIP or GitHub) ───────────
  btnCreate?.addEventListener('click', () => {
    if (btnCreate.disabled || isSubmitting) return;

    if (currentMode === 'zip') {
      submitZipUpload();
    } else {
      submitGitHubImport();
    }
  });

  btnTryAgain?.addEventListener('click', () => {
    clearError();
    resetProgress();
    validateForm();
  });

  // ── ZIP Submission with XMLHttpRequest (Real Progress) ───────
  function submitZipUpload() {
    if (!selectedZipFile) return;

    setSubmitting(true);
    showProgress();
    updateStepper(1, 'Uploading archive to server...', 5);

    const formData = new FormData();
    formData.append('name', nameInput.value.trim());
    formData.append('zip_file', selectedZipFile);
    formData.append('_csrf_token', getCsrfToken());

    const xhr = new XMLHttpRequest();

    xhr.upload.addEventListener('progress', (e) => {
      if (e.lengthComputable) {
        const percent = Math.round((e.loaded / e.total) * 60); // 0-60% for upload phase
        updateProgress(percent, `Uploading archive (${formatBytes(e.loaded)} / ${formatBytes(e.total)})...`);
      }
    });

    xhr.addEventListener('load', () => {
      try {
        const res = parseJsonSafe(xhr.responseText, xhr.status);
        if (xhr.status >= 200 && xhr.status < 300 && res.ok) {
          // Success sequence
          updateStepper(2, 'Archive verified & unpacked.', 50);
          setTimeout(() => {
            updateStepper(3, 'Files scanned & indexed.', 75);
            setTimeout(() => {
              updateStepper(4, 'Detecting languages & frameworks...', 90);
              setTimeout(() => {
                updateStepper(5, 'Ready! Redirecting to workspace...', 100);
                window.CodeLens?.showToast('Project created successfully!', 'success');
                setTimeout(() => {
                  window.location.href = res.data.redirect_url;
                }, 600);
              }, 300);
            }, 300);
          }, 300);
        } else {
          throw new Error(res.error || `Upload failed with HTTP ${xhr.status}`);
        }
      } catch (err) {
        showError(err.message);
        setSubmitting(false);
      }
    });

    xhr.addEventListener('error', () => {
      showError('Network error occurred while uploading. Please check your connection.');
      setSubmitting(false);
    });

    xhr.addEventListener('abort', () => {
      showError('Upload was aborted.');
      setSubmitting(false);
    });

    xhr.open('POST', 'api/upload-zip.php', true);
    xhr.setRequestHeader('Accept', 'application/json');
    xhr.setRequestHeader('X-CSRF-TOKEN', getCsrfToken());
    xhr.send(formData);
  }

  // ── GitHub Submission via Fetch ──────────────────────────────
  async function submitGitHubImport() {
    const name = nameInput.value.trim();
    const url = githubUrlInput.value.trim();
    const branch = branchSelect.value;

    setSubmitting(true);
    showProgress();
    updateStepper(1, `Connecting to repository (${branch} branch)...`, 15);

    try {
      updateStepper(1, 'Shallow cloning repository from GitHub...', 35);

      const res = await fetch('api/github-import.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-CSRF-TOKEN': getCsrfToken(),
        },
        body: JSON.stringify({
          name: name,
          url: url,
          branch: branch,
          _csrf_token: getCsrfToken(),
        }),
      });

      const text = await res.text();
      const data = parseJsonSafe(text, res.status);

      if (!res.ok || !data.ok) {
        throw new Error(data.error || `Failed to import repository (HTTP ${res.status}).`);
      }

      updateStepper(2, 'Commit recorded & tree isolated.', 50);
      setTimeout(() => {
        updateStepper(3, `Indexed ${data.data.file_count || 0} source files.`, 75);
        setTimeout(() => {
          updateStepper(4, 'Detecting languages & frameworks...', 90);
          setTimeout(() => {
            updateStepper(5, 'Ready! Redirecting to workspace...', 100);
            window.CodeLens?.showToast('Repository imported successfully!', 'success');
            setTimeout(() => {
              window.location.href = data.data.redirect_url;
            }, 600);
          }, 300);
        }, 300);
      }, 300);

    } catch (err) {
      showError(err.message);
      setSubmitting(false);
    }
  }

  // ── Stepper & Progress Utilities ─────────────────────────────
  function showProgress() {
    if (progressContainer) progressContainer.classList.remove('hidden');
    clearError();
  }

  function resetProgress() {
    if (progressContainer) progressContainer.classList.add('hidden');
    updateProgress(0, 'Preparing...');
    for (let i = 1; i <= 5; i++) {
      const stepEl = document.getElementById(`step-${i}`);
      if (stepEl) stepEl.classList.remove('opacity-100', 'bg-neu-accent', 'text-white');
      if (stepEl) stepEl.classList.add('opacity-40');
    }
  }

  function updateProgress(percent, label) {
    if (progressBarInner) progressBarInner.style.width = `${percent}%`;
    if (progressPercent) progressPercent.textContent = `${percent}%`;
    if (progressTitle && label) progressTitle.textContent = label;
  }

  function updateStepper(stepNum, label, percent) {
    updateProgress(percent, label);
    for (let i = 1; i <= 5; i++) {
      const stepEl = document.getElementById(`step-${i}`);
      if (!stepEl) continue;
      if (i <= stepNum) {
        stepEl.classList.remove('opacity-40');
        stepEl.classList.add('opacity-100');
      } else {
        stepEl.classList.add('opacity-40');
        stepEl.classList.remove('opacity-100');
      }
    }
  }

  function setSubmitting(submitting) {
    isSubmitting = submitting;
    if (btnCreate) btnCreate.disabled = submitting;
    if (btnSpinner) btnSpinner.classList.toggle('hidden', !submitting);
    if (btnCreateLabel) btnCreateLabel.textContent = submitting ? 'Ingesting Codebase...' : 'Create Project';
  }

  function showError(msg) {
    if (errorMessageText) errorMessageText.textContent = msg;
    if (errorCard) errorCard.classList.remove('hidden');
    if (progressContainer) progressContainer.classList.add('hidden');
    setSubmitting(false);
  }

  function clearError() {
    if (errorCard) errorCard.classList.add('hidden');
  }

  function formatBytes(bytes) {
    if (bytes === 0) return '0 Bytes';
    const k = 1024;
    const sizes = ['Bytes', 'KB', 'MB', 'GB'];
    const i = Math.floor(Math.log(bytes) / Math.log(k));
    return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i];
  }

  // ── Project Deletion Flow ────────────────────────────────────
  document.querySelectorAll('.btn-delete-project').forEach(btn => {
    btn.addEventListener('click', (e) => {
      e.preventDefault();
      const id = btn.getAttribute('data-project-id');
      const name = btn.getAttribute('data-project-name');
      projectToDeleteId = id;

      if (modalProjectName) modalProjectName.textContent = `"${name}" (#${id})`;
      window.CodeLens?.openModal('delete-project-modal');
    });
  });

  btnConfirmDelete?.addEventListener('click', async () => {
    if (!projectToDeleteId) return;

    btnConfirmDelete.disabled = true;
    btnConfirmDelete.textContent = 'Deleting...';

    try {
      const res = await fetch('api/project-delete.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-CSRF-TOKEN': getCsrfToken(),
        },
        body: JSON.stringify({
          id: projectToDeleteId,
          _csrf_token: getCsrfToken(),
        }),
      });

      const text = await res.text();
      const data = parseJsonSafe(text, res.status);
      if (!res.ok || !data.ok) {
        throw new Error(data.error || `Failed to delete project (HTTP ${res.status}).`);
      }

      window.CodeLens?.closeModal('delete-project-modal');
      window.CodeLens?.showToast('Project deleted successfully', 'success');

      // Remove row with animation
      const row = document.getElementById(`recent-project-row-${projectToDeleteId}`);
      if (row) {
        row.style.opacity = '0';
        row.style.transition = 'opacity 300ms';
        setTimeout(() => row.remove(), 300);
      } else {
        setTimeout(() => window.location.reload(), 400);
      }

    } catch (err) {
      window.CodeLens?.showToast(err.message, 'error');
    } finally {
      btnConfirmDelete.disabled = false;
      btnConfirmDelete.textContent = 'Delete Project';
      projectToDeleteId = null;
    }
  });
}
