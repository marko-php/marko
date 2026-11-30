export default {
	sidebar: [
		{ label: 'Section', items: [{ label: 'Overview', slug: 'section' }] },
		{ label: 'Packages', items: [{ autogenerate: { directory: 'packages' } }] },
		{ label: 'Guides', items: [{ label: 'Listed', slug: 'guides/listed' }] },
	],
};
