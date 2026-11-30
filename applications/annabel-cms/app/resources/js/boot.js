const data = globalThis.document?.getElementById('admin-boot')
  ?? globalThis.document?.getElementById('setup-boot');

export const boot = data ? JSON.parse(data.textContent) : {};
