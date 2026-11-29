export async function setupRequest(endpoint, csrfToken, body) {
  const headers = { Accept: 'application/json' };
  if (body !== undefined) {
    headers['Content-Type'] = 'application/json';
    headers['X-CSRF-TOKEN'] = csrfToken;
  }
  const response = await fetch(endpoint ? `/setup/${endpoint}` : '/setup', {
    method: body === undefined ? 'GET' : 'POST',
    headers,
    body: body === undefined ? undefined : JSON.stringify(body),
    credentials: 'same-origin',
    cache: 'no-store',
    redirect: 'error',
  });
  const data = await response.json().catch(() => ({}));
  if (!response.ok) {
    const error = new Error(data.code || 'operation_failed');
    error.status = response.status;
    error.reference = data.reference;
    throw error;
  }
  return data;
}
