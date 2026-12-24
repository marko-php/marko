// @ts-check
import { defineConfig } from 'astro/config';
import starlight from '@astrojs/starlight';
import { unified } from '@astrojs/markdown-remark';
import { readFileSync } from 'node:fs';

const arcadeDark = JSON.parse(
	readFileSync(new URL('./src/themes/arcade-dark.json', import.meta.url), 'utf-8')
);

const latteGrammar = JSON.parse(
	readFileSync(new URL('./src/grammars/latte.tmLanguage.json', import.meta.url), 'utf-8')
);
latteGrammar.name = 'latte';

// https://astro.build/config
export default defineConfig({
	site: 'https://marko.build',
	base: '/docs',
	// Starlight 0.43 follows Astro's setting instead of forcing 'where'; keep the
	// low-specificity scoped styles so src/styles/custom.css overrides still win.
	scopedStyleStrategy: 'where',
	// Keep the Astro 6 unified pipeline: Sätteri's smartypants turns `--flag` into an en dash and `---` into an em dash.
	markdown: { processor: unified() },
	// Astro 7 defaults to 'jsx', which drops whitespace between inline elements.
	compressHTML: true,
	// Docs content is symlinked from packages/docs-markdown/docs. preserveSymlinks
	// keeps Vite resolving imports (e.g. @astrojs/starlight/components in .mdx
	// pages) from the symlink path so they find docs/node_modules, not the
	// package's real location which has no node_modules.
	vite: {
		resolve: {
			preserveSymlinks: true,
		},
	},
	integrations: [
		starlight({
			title: 'MARKO DOCS',
			components: {
				ThemeSelect: './src/components/ThemeSelect.astro',
			},
			expressiveCode: {
				themes: [arcadeDark],
				shiki: {
					langs: [latteGrammar, 'twig', 'dotenv'],
					langAlias: {
						env: 'dotenv',
					},
				},
			},
			social: [
				{ icon: 'github', label: 'GitHub', href: 'https://github.com/markshust/marko' },
			],
			editLink: {
				baseUrl: 'https://github.com/markshust/marko/edit/develop/docs/',
			},
			customCss: [
				'./src/styles/custom.css',
				'@fontsource/press-start-2p/400.css',
				'@fontsource/inter/400.css',
				'@fontsource/inter/600.css',
				'@fontsource/jetbrains-mono/400.css',
				'@fontsource/jetbrains-mono/600.css',
			],
			head: [
				{
					tag: 'script',
					attrs: { async: true, src: 'https://www.googletagmanager.com/gtag/js?id=G-GL7RRCK8GN' },
				},
				{
					tag: 'script',
					content: `window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config','G-GL7RRCK8GN');`,
				},
				{
					tag: 'meta',
					attrs: {
						property: 'og:image',
						content: 'https://marko.build/docs/og-image.png',
					},
				},
				{
					tag: 'meta',
					attrs: {
						name: 'color-scheme',
						content: 'dark',
					},
				},
				{
					tag: 'script',
					attrs: { is: 'inline' },
					content: `document.documentElement.dataset.theme='dark';try{localStorage.setItem('starlight-theme','dark')}catch(e){}`,
				},
				{
					tag: 'script',
					content: `document.addEventListener('DOMContentLoaded',()=>{document.documentElement.dataset.theme='dark';document.querySelectorAll('.social-icons a').forEach(a=>{a.setAttribute('target','_blank');a.setAttribute('rel','me noopener')})})`,
				},
				{
					tag: 'script',
					content: `document.addEventListener('DOMContentLoaded',()=>{const el=document.querySelector('[data-no-scanlines]');if(!el)return;const b=document.body;b.classList.add('has-no-scanlines');const header=document.querySelector('header');const sync=()=>{const r=el.getBoundingClientRect();const top=Math.max(r.top,header?header.getBoundingClientRect().bottom:0);b.style.setProperty('--no-scanlines-x',r.left+'px');b.style.setProperty('--no-scanlines-y',top+'px');b.style.setProperty('--no-scanlines-w',r.width+'px');b.style.setProperty('--no-scanlines-h',Math.max(0,r.bottom-top)+'px')};sync();addEventListener('scroll',sync,{passive:true});addEventListener('resize',sync)})`,
				},
				{
					tag: 'script',
					content: `document.addEventListener('DOMContentLoaded',()=>{const frames=[...document.querySelectorAll('iframe[data-no-captions]')];if(!frames.length)return;const send=(f,msg)=>f.contentWindow&&f.contentWindow.postMessage(JSON.stringify(msg),'*');frames.forEach(f=>{const listen=()=>send(f,{event:'listening',id:f.src});f.addEventListener('load',listen);listen()});addEventListener('message',e=>{if(!/youtube(-nocookie)?\\.com$/.test(new URL(e.origin).hostname))return;let d;try{d=JSON.parse(e.data)}catch{return}const state=d.event==='onStateChange'?d.info:d.info&&d.info.playerState;if(state!==1)return;const f=frames.find(f=>f.contentWindow===e.source);if(!f)return;send(f,{event:'command',func:'unloadModule',args:['captions']});send(f,{event:'command',func:'unloadModule',args:['cc']})})})`,
				},
			],
			sidebar: [
				{
					label: 'Getting Started',
					items: [
						{ label: 'Introduction', slug: 'getting-started/introduction' },
						{ label: 'Installation', slug: 'getting-started/installation' },
						{ label: 'Your First Application', slug: 'getting-started/first-application' },
						{ label: 'Project Structure', slug: 'getting-started/project-structure' },
						{ label: 'Configuration', slug: 'getting-started/configuration' },
					],
				},
				{
					label: 'Concepts',
					items: [
						{ label: 'Modularity', slug: 'concepts/modularity' },
						{ label: 'Dependency Injection', slug: 'concepts/dependency-injection' },
						{ label: 'Preferences', slug: 'concepts/preferences' },
						{ label: 'Plugins', slug: 'concepts/plugins' },
						{ label: 'Events & Observers', slug: 'concepts/events' },
						{ label: 'Known Drivers', slug: 'concepts/known-drivers' },
					],
				},
				{
					label: 'Packages',
					items: [{ autogenerate: { directory: 'packages' } }],
				},
				{
					label: 'Guides',
					items: [
						{ label: 'Routing', slug: 'guides/routing' },
						{ label: 'Layouts', slug: 'guides/layout' },
						{ label: 'Database', slug: 'guides/database' },
						{ label: 'Authentication', slug: 'guides/authentication' },
						{ label: 'Caching', slug: 'guides/caching' },
						{ label: 'Mail', slug: 'guides/mail' },
						{ label: 'Queues', slug: 'guides/queues' },
						{ label: 'Real-time Events', slug: 'guides/real-time' },
						{ label: 'File Storage', slug: 'guides/file-storage' },
						{ label: 'Notifications', slug: 'guides/notifications' },
						{ label: 'Scheduling', slug: 'guides/scheduling' },
						{ label: 'Logging', slug: 'guides/logging' },
						{ label: 'Validation', slug: 'guides/validation' },
						{ label: 'Error Handling', slug: 'guides/error-handling' },
						{ label: 'Testing', slug: 'guides/testing' },
						{ label: 'Going to Production', slug: 'guides/production' },
						{ label: 'Upgrading', slug: 'guides/upgrading' },
						{ label: 'Versioning and Compatibility', slug: 'guides/compatibility' },
						{ label: 'Coming From Magento', slug: 'guides/coming-from-magento' },
						{ label: 'Coming From Laravel', slug: 'guides/coming-from-laravel' },
					],
				},
				{
					label: 'Tutorials',
					items: [
						{ label: 'Create a Custom Module', slug: 'tutorials/custom-module' },
						{ label: 'Build a Blog', slug: 'tutorials/build-a-blog' },
						{ label: 'Build a REST API', slug: 'tutorials/build-a-rest-api' },
						{ label: 'Build a Real-time Chat', slug: 'tutorials/build-a-chat' },
						{ label: 'Build an Admin Panel', slug: 'tutorials/build-an-admin-panel' },
					],
				},
				{
					label: 'AI-assisted Development',
					items: [
						{ label: 'Overview', slug: 'ai-assisted-development' },
						{ label: 'Installation', slug: 'ai-assisted-development/installation' },
						{
							label: 'Per-agent Setup',
							items: [
								{ label: 'Claude Code', slug: 'ai-assisted-development/agents/claude-code' },
								{ label: 'Codex', slug: 'ai-assisted-development/agents/codex' },
								{ label: 'Cursor', slug: 'ai-assisted-development/agents/cursor' },
								{ label: 'GitHub Copilot', slug: 'ai-assisted-development/agents/copilot' },
								{ label: 'Gemini CLI', slug: 'ai-assisted-development/agents/gemini-cli' },
								{ label: 'Junie', slug: 'ai-assisted-development/agents/junie' },
							],
						},
						{ label: 'Upgrading with an Agent', slug: 'ai-assisted-development/upgrading' },
						{ label: 'MCP Reference', slug: 'ai-assisted-development/mcp' },
						{ label: 'LSP Reference', slug: 'ai-assisted-development/lsp' },
						{ label: 'Verification Checklist', slug: 'ai-assisted-development/verification-checklist' },
						{ label: 'Contributing', slug: 'ai-assisted-development/contributing' },
						{ label: 'Troubleshooting', slug: 'ai-assisted-development/troubleshooting' },
						{ label: 'Architecture', slug: 'ai-assisted-development/architecture' },
					],
				},
			],
		}),
	],
});
