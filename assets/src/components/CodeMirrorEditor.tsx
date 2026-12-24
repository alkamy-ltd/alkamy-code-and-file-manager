import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import { basicSetup } from 'codemirror';
import { Compartment, EditorState, type Extension } from '@codemirror/state';
import { EditorView, keymap } from '@codemirror/view';
import { indentWithTab } from '@codemirror/commands';
import { php } from '@codemirror/lang-php';
import { javascript } from '@codemirror/lang-javascript';
import { css } from '@codemirror/lang-css';
import { html } from '@codemirror/lang-html';
import { json } from '@codemirror/lang-json';
import { markdown } from '@codemirror/lang-markdown';
import { xml } from '@codemirror/lang-xml';
import { sql } from '@codemirror/lang-sql';
import { oneDark } from '@codemirror/theme-one-dark';

export type CodeMirrorLanguage =
	| 'php'
	| 'php-full'
	| 'js'
	| 'ts'
	| 'css'
	| 'html'
	| 'json'
	| 'markdown'
	| 'xml'
	| 'sql'
	| 'plaintext';

export function languageFromExtension( ext: string ): CodeMirrorLanguage {
	switch ( ext.toLowerCase() ) {
		case 'php':
		case 'phtml':
			return 'php-full';
		case 'js':
		case 'mjs':
		case 'cjs':
		case 'jsx':
			return 'js';
		case 'ts':
		case 'tsx':
			return 'ts';
		case 'css':
		case 'scss':
		case 'less':
			return 'css';
		case 'html':
		case 'htm':
			return 'html';
		case 'json':
			return 'json';
		case 'md':
		case 'markdown':
			return 'markdown';
		case 'xml':
		case 'svg':
			return 'xml';
		case 'sql':
			return 'sql';
		default:
			return 'plaintext';
	}
}

function getLanguageExtension( language: CodeMirrorLanguage ): Extension {
	switch ( language ) {
		case 'php':
			return php( { plain: true } );
		case 'php-full':
			return php( { plain: false } );
		case 'js':
			return javascript( { jsx: true } );
		case 'ts':
			return javascript( { jsx: true, typescript: true } );
		case 'css':
			return css();
		case 'html':
			return html();
		case 'json':
			return json();
		case 'markdown':
			return markdown();
		case 'xml':
			return xml();
		case 'sql':
			return sql();
		default:
			return [];
	}
}

const baseTheme = EditorView.theme( {
	'&': {
		height: '100%',
		fontSize: '13px',
	},
	'&.cm-focused': {
		outline: 'none',
	},
	'.cm-scroller': {
		fontFamily:
			'ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace',
		lineHeight: '1.6',
	},
	'.cm-content': {
		padding: '10px 4px',
	},
	'.cm-gutters': {
		borderRight: '1px solid var(--wpds-color-stroke-surface-neutral-weak, #e0e0e0)',
	},
} );

const lightTheme = EditorView.theme( {
	'&': {
		backgroundColor: '#ffffff',
		color: '#1e1e1e',
	},
	'.cm-gutters': {
		backgroundColor: '#f8f9fa',
		color: '#757575',
	},
	'.cm-activeLine': {
		backgroundColor: 'rgba(56, 88, 233, 0.05)',
	},
	'.cm-activeLineGutter': {
		backgroundColor: 'rgba(56, 88, 233, 0.08)',
	},
} );

const STORAGE_THEME = 'alkamy-cfm:editor-dark';
const STORAGE_WRAP = 'alkamy-cfm:editor-wrap';

function readStoredBool( key: string, fallback: boolean ): boolean {
	try {
		const raw = window.localStorage.getItem( key );
		if ( raw === null ) {
			return fallback;
		}
		return raw === '1';
	} catch {
		return fallback;
	}
}

export interface CodeMirrorEditorProps {
	value: string;
	language: CodeMirrorLanguage;
	onChange?: ( value: string ) => void;
	onSave?: () => void;
	readOnly?: boolean;
	minHeight?: string;
	label?: string;
	extraToolbar?: React.ReactNode;
}

export function CodeMirrorEditor( {
	value,
	language,
	onChange,
	onSave,
	readOnly = false,
	minHeight = '420px',
	label,
	extraToolbar,
}: CodeMirrorEditorProps ) {
	const hostRef = useRef< HTMLDivElement | null >( null );
	const viewRef = useRef< EditorView | null >( null );
	const langCompartment = useRef( new Compartment() );
	const themeCompartment = useRef( new Compartment() );
	const wrapCompartment = useRef( new Compartment() );
	const readOnlyCompartment = useRef( new Compartment() );
	const onChangeRef = useRef( onChange );
	const onSaveRef = useRef( onSave );
	const initialValueRef = useRef( value );

	onChangeRef.current = onChange;
	onSaveRef.current = onSave;

	const [ isDark, setIsDark ] = useState< boolean >( () =>
		readStoredBool( STORAGE_THEME, false )
	);
	const [ isWrapped, setIsWrapped ] = useState< boolean >( () =>
		readStoredBool( STORAGE_WRAP, true )
	);
	const [ isExpanded, setIsExpanded ] = useState( false );
	const [ copied, setCopied ] = useState( false );

	const lineCount = value ? value.split( '\n' ).length : 1;

	useEffect( () => {
		if ( ! hostRef.current ) {
			return;
		}

		const saveKeymap = keymap.of( [
			{
				key: 'Mod-s',
				run: () => {
					if ( onSaveRef.current ) {
						onSaveRef.current();
						return true;
					}
					return false;
				},
			},
			indentWithTab,
		] );

		const updateListener = EditorView.updateListener.of( ( update ) => {
			if ( update.docChanged && onChangeRef.current ) {
				onChangeRef.current( update.state.doc.toString() );
			}
		} );

		const state = EditorState.create( {
			doc: initialValueRef.current,
			extensions: [
				basicSetup,
				baseTheme,
				saveKeymap,
				langCompartment.current.of( getLanguageExtension( language ) ),
				themeCompartment.current.of( isDark ? oneDark : lightTheme ),
				wrapCompartment.current.of( isWrapped ? EditorView.lineWrapping : [] ),
				readOnlyCompartment.current.of( EditorState.readOnly.of( readOnly ) ),
				updateListener,
			],
		} );

		const view = new EditorView( {
			state,
			parent: hostRef.current,
		} );
		viewRef.current = view;

		return () => {
			view.destroy();
			viewRef.current = null;
		};
		// Mount once; dynamic props update via compartments below.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	// Sync external value changes (e.g. revision restore or switching files).
	useEffect( () => {
		const view = viewRef.current;
		if ( ! view ) {
			return;
		}
		const current = view.state.doc.toString();
		if ( current !== value ) {
			view.dispatch( {
				changes: {
					from: 0,
					to: current.length,
					insert: value,
				},
			} );
		}
	}, [ value ] );

	useEffect( () => {
		viewRef.current?.dispatch( {
			effects: langCompartment.current.reconfigure(
				getLanguageExtension( language )
			),
		} );
	}, [ language ] );

	useEffect( () => {
		try {
			window.localStorage.setItem( STORAGE_THEME, isDark ? '1' : '0' );
		} catch {
			// Ignore storage failures.
		}
		viewRef.current?.dispatch( {
			effects: themeCompartment.current.reconfigure(
				isDark ? oneDark : lightTheme
			),
		} );
	}, [ isDark ] );

	useEffect( () => {
		try {
			window.localStorage.setItem( STORAGE_WRAP, isWrapped ? '1' : '0' );
		} catch {
			// Ignore storage failures.
		}
		viewRef.current?.dispatch( {
			effects: wrapCompartment.current.reconfigure(
				isWrapped ? EditorView.lineWrapping : []
			),
		} );
	}, [ isWrapped ] );

	useEffect( () => {
		viewRef.current?.dispatch( {
			effects: readOnlyCompartment.current.reconfigure(
				EditorState.readOnly.of( readOnly )
			),
		} );
	}, [ readOnly ] );

	useEffect( () => {
		if ( ! isExpanded ) {
			return;
		}
		const onKey = ( e: KeyboardEvent ) => {
			if ( e.key === 'Escape' ) {
				setIsExpanded( false );
			}
		};
		window.addEventListener( 'keydown', onKey );
		return () => window.removeEventListener( 'keydown', onKey );
	}, [ isExpanded ] );

	const handleCopy = async () => {
		try {
			await navigator.clipboard.writeText( value );
			setCopied( true );
			window.setTimeout( () => setCopied( false ), 1600 );
		} catch {
			// Clipboard unavailable.
		}
	};

	const langLabel = language.replace( '-full', '' ).toUpperCase();

	return (
		<div
			className={ `alkamy-cfm-codebox ${ isDark ? 'is-dark' : 'is-light' } ${
				isExpanded ? 'is-expanded' : ''
			}` }
		>
			<div className="alkamy-cfm-codebox__toolbar">
				<div className="alkamy-cfm-codebox__meta">
					<span className="alkamy-cfm-badge alkamy-cfm-badge--lang">{ langLabel }</span>
					{ label && <span className="alkamy-cfm-codebox__label">{ label }</span> }
					<span className="alkamy-cfm-codebox__stats">
						{ `${ lineCount } ${ lineCount === 1 ? 'line' : 'lines' } · ${ value.length } chars` }
					</span>
				</div>
				<div className="alkamy-cfm-codebox__controls">
					{ extraToolbar }
					<Button
						size="small"
						variant="tertiary"
						onClick={ () => setIsWrapped( ( w ) => ! w ) }
					>
						{ isWrapped
							? __( 'Wrap: On', 'alkamy-code-and-file-manager' )
							: __( 'Wrap: Off', 'alkamy-code-and-file-manager' ) }
					</Button>
					<Button
						size="small"
						variant="tertiary"
						onClick={ () => setIsDark( ( d ) => ! d ) }
					>
						{ isDark
							? __( 'Light theme', 'alkamy-code-and-file-manager' )
							: __( 'Dark theme', 'alkamy-code-and-file-manager' ) }
					</Button>
					<Button
						size="small"
						variant="tertiary"
						onClick={ () => void handleCopy() }
					>
						{ copied
							? __( 'Copied', 'alkamy-code-and-file-manager' )
							: __( 'Copy', 'alkamy-code-and-file-manager' ) }
					</Button>
					<Button
						size="small"
						variant="tertiary"
						onClick={ () => setIsExpanded( ( ex ) => ! ex ) }
					>
						{ isExpanded
							? __( 'Exit full screen', 'alkamy-code-and-file-manager' )
							: __( 'Expand', 'alkamy-code-and-file-manager' ) }
					</Button>
				</div>
			</div>
			<div
				ref={ hostRef }
				className="alkamy-cfm-codebox__editor"
				style={ isExpanded ? undefined : { minHeight } }
			/>
		</div>
	);
}
