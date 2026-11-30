import { createApp } from 'vue';
import '@codemonster-ru/ui-tokens/tokens.css';
import '@codemonster-ru/ui-css/styles.css';
import SetupApp from './SetupApp.vue';
import '../css/setup.css';

const data = document.getElementById('setup-boot');
const app = createApp(SetupApp, {
  boot: data ? JSON.parse(data.textContent) : {},
});

app.mount('#setup-app');
