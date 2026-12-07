/**
 * CodeLens AI — API Fetch Wrapper
 * Provides a thin wrapper around fetch() with CSRF token injection,
 * JSON parsing, and standardised error handling.
 */

const Api = (() => {
  const BASE = document.querySelector('meta[name="base-url"]')?.content
    || window.location.origin;

  /**
   * Read the CSRF token from the meta tag (set in head.php).
   */
  function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
  }

  /**
   * Make a JSON API request.
   * @param {string}  endpoint - Relative to /api/ (e.g. '?action=health')
   * @param {Object}  options  - fetch options override
   * @returns {Promise<any>}
   */
  async function request(endpoint, options = {}) {
    const url = `${BASE}/api/${endpoint}`;

    const headers = {
      'Content-Type': 'application/json',
      'Accept': 'application/json',
      'X-CSRF-TOKEN': csrfToken(),
      ...(options.headers || {}),
    };

    try {
      const res = await fetch(url, {
        ...options,
        headers,
        credentials: 'same-origin',
      });

      const text = await res.text();
      let data;
      try {
        data = JSON.parse(text);
      } catch {
        throw new Error(`The server returned an unexpected response (HTTP ${res.status}). Check storage/logs/php-error.log`);
      }

      if (!res.ok) {
        const msg = data.error || data.message || `HTTP ${res.status}`;
        throw new Error(msg);
      }

      return data;
    } catch (err) {
      // Show toast if available, then rethrow
      if (window.CodeLens?.showToast) {
        window.CodeLens.showToast(err.message, 'error');
      }
      throw err;
    }
  }

  return {
    get:  (endpoint) => request(endpoint, { method: 'GET' }),
    post: (endpoint, body) => request(endpoint, {
      method: 'POST',
      body: JSON.stringify(body),
    }),
    put: (endpoint, body) => request(endpoint, {
      method: 'PUT',
      body: JSON.stringify(body),
    }),
    delete: (endpoint) => request(endpoint, { method: 'DELETE' }),
  };
})();

// Expose globally
window.Api = Api;
