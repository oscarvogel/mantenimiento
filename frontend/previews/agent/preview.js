import { createApp } from 'vue'
import '@fontsource-variable/inter/wght.css'
import '../../src/styles.css'
import { initializeTheme } from '../../src/ui/theme.js'
import AgentWorkspace from './AgentWorkspace.vue'
import { preview } from './examples.js'

initializeTheme()
createApp(AgentWorkspace, { data: preview }).mount('#agent')
