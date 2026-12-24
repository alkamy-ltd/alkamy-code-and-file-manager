import { createRoot } from '@wordpress/element';
import { ThemeProvider } from '@wordpress/theme';
import '@wordpress/theme/design-tokens.css';
import '@wordpress/dataviews/build-style/style.css';
import './style.scss';
import { ScriptsScreen } from './components/ScriptsScreen';
import { SnippetEditorScreen } from './components/SnippetEditorScreen';
import { FileEditorScreen } from './components/FileEditorScreen';
import { ToolsScreen } from './components/ToolsScreen';

function App() {
	const boot = window.alkamyCfmBoot;
	if ( ! boot ) {
		return null;
	}

	switch ( boot.screen ) {
		case 'editor':
			return <SnippetEditorScreen boot={ boot } />;
		case 'files':
			return <FileEditorScreen boot={ boot } />;
		case 'tools':
			return <ToolsScreen boot={ boot } />;
		case 'snippets':
		default:
			return <ScriptsScreen boot={ boot } />;
	}
}

function mount() {
	const rootEl = document.getElementById( 'alkamy-cfm-root' );
	if ( ! rootEl || ! window.alkamyCfmBoot ) {
		return;
	}

	const root = createRoot( rootEl );
	root.render(
		<ThemeProvider color={ { primary: '#3858e9', background: '#ffffff' } }>
			<App />
		</ThemeProvider>
	);
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', mount );
} else {
	mount();
}
