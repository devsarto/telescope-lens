
// A small application with Vue. Its errors go the way the guide says.
import axios from 'axios';
import { createApp, h } from 'vue';

const app = createApp({
    render: () => h('button', { id: 'pay', onClick: () => { throw new TypeError(`paying failed ${location.search}`); } }, 'Pay'),
});
app.config.errorHandler = (error) => reportError(error);
app.mount('#app');
window.axios = axios;
