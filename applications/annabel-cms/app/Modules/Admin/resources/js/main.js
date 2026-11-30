import { createApp } from 'vue';
import '@codemonster-ru/ui-tokens/tokens.css';
import '@codemonster-ru/ui-css/styles.css';
import AdminApp from './AdminApp.vue';
import { boot } from '../../../../resources/js/boot.js';
import '../css/admin.css';
import faviconUrl from '../images/codemonster-icon.svg';

void faviconUrl;

const app = createApp(AdminApp, {
  boot,
});

app.mount('#admin-app');
