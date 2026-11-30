const data = document.getElementById('admin-boot');

export const boot = data ? JSON.parse(data.textContent) : {};
