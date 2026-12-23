import { createApp } from 'vue'
import App from './App.vue'
import { sweep } from './drafts/store'
import { router } from './router'
import './styles.css'

sweep(new Date())
createApp(App).use(router).mount('#plexus')
