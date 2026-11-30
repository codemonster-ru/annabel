import { createApp } from 'vue';
import '@codemonster-ru/ui-tokens/tokens.css';
import '@codemonster-ru/ui-css/styles.css';
import SetupApp from './SetupApp.vue';
import { boot } from '../../../../resources/js/boot.js';
import '../css/setup.css';

const app = createApp(SetupApp, {
  boot,
});

app.mount('#setup-app');
