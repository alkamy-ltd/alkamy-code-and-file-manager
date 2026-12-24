import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';
import { Page } from '@wordpress/admin-ui';
import {
	Button,
	CustomSelectControl,
	DropdownMenu,
	MenuGroup,
	MenuItem,
	Modal,
	Notice,
	Spinner,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { moreVertical } from '@wordpress/icons';
import { PluginFooter } from './PluginFooter';
import { ScreenTabs } from './ScreenTabs';
import { CodeMirrorEditor } from './CodeMirrorEditor';
import type {
	BootPayload,
	ConditionRule,
	ConditionRuleType,
	JsMode,
	RevisionItem,
	ScriptDraft,
	ScriptItem,
	ScriptPosition,
	SnippetLanguage,
	SnippetScope,
} from '../types';

const LANGUAGE_OPTIONS: Array< { key: SnippetLanguage; name: string } > = [
	{ key: 'html', name: __( 'HTML / Universal Script', 'alkamy-code-and-file-manager' ) },
	{ key: 'css', name: __( 'CSS Stylesheet', 'alkamy-code-and-file-manager' ) },
	{ key: 'js', name: __( 'JavaScript', 'alkamy-code-and-file-manager' ) },
	{ key: 'php', name: __( 'PHP (Guarded)', 'alkamy-code-and-file-manager' ) },
];

const POSITION_OPTIONS: Array< { key: ScriptPosition; name: string } > = [
	{ key: 'header', name: __( 'Header (wp_head)', 'alkamy-code-and-file-manager' ) },
	{ key: 'body', name: __( 'Opening Body (wp_body_open)', 'alkamy-code-and-file-manager' ) },
	{ key: 'footer', name: __( 'Footer (wp_footer)', 'alkamy-code-and-file-manager' ) },
	{ key: 'admin_head', name: __( 'Admin Head (admin_head)', 'alkamy-code-and-file-manager' ) },
	{ key: 'admin_footer', name: __( 'Admin Footer (admin_footer)', 'alkamy-code-and-file-manager' ) },
	{ key: 'shortcode', name: __( 'Shortcode ([alkamy_code])', 'alkamy-code-and-file-manager' ) },
];

const PHP_SCOPE_OPTIONS: Array< { key: SnippetScope; name: string } > = [
	{ key: 'everywhere', name: __( 'Everywhere (Frontend & Admin)', 'alkamy-code-and-file-manager' ) },
	{ key: 'frontend', name: __( 'Frontend only', 'alkamy-code-and-file-manager' ) },
	{ key: 'admin', name: __( 'Admin only', 'alkamy-code-and-file-manager' ) },
	{ key: 'run_once', name: __( 'Run once (Manual trigger)', 'alkamy-code-and-file-manager' ) },
];

const JS_MODE_OPTIONS: Array< { key: JsMode; name: string } > = [
	{ key: 'inline', name: __( 'Inline <script>', 'alkamy-code-and-file-manager' ) },
	{ key: 'defer', name: __( 'On DOMContentLoaded', 'alkamy-code-and-file-manager' ) },
	{ key: 'module', name: __( 'ES Module (type="module")', 'alkamy-code-and-file-manager' ) },
];

const CONDITION_TYPES: Array< { key: ConditionRuleType; name: string } > = [
	{ key: 'url_path', name: __( 'URL Path', 'alkamy-code-and-file-manager' ) },
	{ key: 'wc_page', name: __( 'WooCommerce Page', 'alkamy-code-and-file-manager' ) },
	{ key: 'post_type', name: __( 'Post Type', 'alkamy-code-and-file-manager' ) },
	{ key: 'page_ids', name: __( 'Page / Post IDs', 'alkamy-code-and-file-manager' ) },
	{ key: 'user_logged_in', name: __( 'User Logged In', 'alkamy-code-and-file-manager' ) },
	{ key: 'user_role', name: __( 'User Role', 'alkamy-code-and-file-manager' ) },
	{ key: 'device', name: __( 'Device Type', 'alkamy-code-and-file-manager' ) },
	{ key: 'schedule', name: __( 'Schedule (UTC)', 'alkamy-code-and-file-manager' ) },
];

const OPERATORS_BY_TYPE: Record< ConditionRuleType, Array< { key: string; name: string } > > = {
	page_ids: [
		{ key: 'is', name: __( 'Is one of', 'alkamy-code-and-file-manager' ) },
		{ key: 'is_not', name: __( 'Is not one of', 'alkamy-code-and-file-manager' ) },
	],
	post_type: [
		{ key: 'is', name: __( 'Is', 'alkamy-code-and-file-manager' ) },
		{ key: 'is_not', name: __( 'Is not', 'alkamy-code-and-file-manager' ) },
	],
	url_path: [
		{ key: 'contains', name: __( 'Contains', 'alkamy-code-and-file-manager' ) },
		{ key: 'not_contains', name: __( 'Does not contain', 'alkamy-code-and-file-manager' ) },
		{ key: 'starts_with', name: __( 'Starts with', 'alkamy-code-and-file-manager' ) },
		{ key: 'equals', name: __( 'Equals', 'alkamy-code-and-file-manager' ) },
		{ key: 'regex', name: __( 'Matches regex', 'alkamy-code-and-file-manager' ) },
	],
	wc_page: [
		{ key: 'is', name: __( 'Is', 'alkamy-code-and-file-manager' ) },
		{ key: 'is_not', name: __( 'Is not', 'alkamy-code-and-file-manager' ) },
	],
	user_logged_in: [ { key: 'is', name: __( 'Is', 'alkamy-code-and-file-manager' ) } ],
	user_role: [
		{ key: 'is', name: __( 'Has role', 'alkamy-code-and-file-manager' ) },
		{ key: 'is_not', name: __( 'Does not have role', 'alkamy-code-and-file-manager' ) },
	],
	device: [ { key: 'is', name: __( 'Is', 'alkamy-code-and-file-manager' ) } ],
	schedule: [
		{ key: 'after', name: __( 'On or after (UTC)', 'alkamy-code-and-file-manager' ) },
		{ key: 'before', name: __( 'On or before (UTC)', 'alkamy-code-and-file-manager' ) },
	],
};

const WC_PAGE_OPTIONS = [
	{ key: 'shop', name: __( 'Shop archive', 'alkamy-code-and-file-manager' ) },
	{ key: 'product', name: __( 'Single product', 'alkamy-code-and-file-manager' ) },
	{ key: 'cart', name: __( 'Cart', 'alkamy-code-and-file-manager' ) },
	{ key: 'checkout', name: __( 'Checkout', 'alkamy-code-and-file-manager' ) },
	{ key: 'account', name: __( 'My Account', 'alkamy-code-and-file-manager' ) },
	{ key: 'order_received', name: __( 'Order Received / Thank You', 'alkamy-code-and-file-manager' ) },
];

const STARTERS: Record< SnippetLanguage, string > = {
	html: '<!-- Custom HTML / tracking snippet -->\n',
	css: '/* Custom CSS snippet */\n',
	js: '// Custom JavaScript snippet\n',
	php: '// Custom PHP snippet (omit the opening <?php tag).\n// Executed via the guarded circuit-breaker runner.\n\n',
};

const EMPTY_DRAFT: ScriptDraft = {
	title: '',
	description: '',
	language: 'html',
	enabled: false,
	position: 'footer',
	scope: 'frontend',
	priority: 10,
	jsMode: 'inline',
	pages: '',
	tags: [],
	locked: false,
	conditions: { match: 'all', rules: [] },
	code: '',
};

function defaultRuleFor( type: ConditionRuleType ): ConditionRule {
	const op = OPERATORS_BY_TYPE[ type ][ 0 ]?.key ?? 'is';
	switch ( type ) {
		case 'wc_page':
			return { type, operator: op, value: 'checkout' };
		case 'user_logged_in':
			return { type, operator: op, value: 'yes' };
		case 'device':
			return { type, operator: op, value: 'mobile' };
		case 'post_type':
			return { type, operator: op, value: 'page' };
		case 'user_role':
			return { type, operator: op, value: 'administrator' };
		case 'schedule':
			return { type, operator: op, value: new Date().toISOString().slice( 0, 16 ) + 'Z' };
		default:
			return { type, operator: op, value: '' };
	}
}

function buildLineDiff( oldText: string, newText: string ): Array< { kind: 'same' | 'add' | 'del'; text: string } > {
	const a = oldText.split( '\n' );
	const b = newText.split( '\n' );
	const out: Array< { kind: 'same' | 'add' | 'del'; text: string } > = [];
	const max = Math.max( a.length, b.length );
	for ( let i = 0; i < max; i++ ) {
		const left = a[ i ];
		const right = b[ i ];
		if ( left === right ) {
			if ( left !== undefined ) {
				out.push( { kind: 'same', text: left } );
			}
		} else {
			if ( left !== undefined ) {
				out.push( { kind: 'del', text: left } );
			}
			if ( right !== undefined ) {
				out.push( { kind: 'add', text: right } );
			}
		}
	}
	return out;
}

export function SnippetEditorScreen( { boot }: { boot: BootPayload } ) {
	const [ snippetId, setSnippetId ] = useState< number >( boot.snippetId || 0 );
	const isNew = snippetId === 0;

	const [ record, setRecord ] = useState< ScriptItem | null >( null );
	const [ draft, setDraft ] = useState< ScriptDraft >( () => ( {
		...EMPTY_DRAFT,
		code: boot.snippetId ? '' : STARTERS.html,
	} ) );
	const [ tagInput, setTagInput ] = useState( '' );
	const [ dirty, setDirty ] = useState( false );
	const [ isLoading, setIsLoading ] = useState( ! isNew );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );
	const [ notice, setNotice ] = useState< string | null >( null );

	const [ phpCheckResult, setPhpCheckResult ] = useState< {
		valid: boolean;
		message: string;
		line: number;
	} | null >( null );
	const [ isCheckingPhp, setIsCheckingPhp ] = useState( false );

	const [ runOutput, setRunOutput ] = useState< {
		ok: boolean;
		output: string;
		error: string;
	} | null >( null );
	const [ isRunningOnce, setIsRunningOnce ] = useState( false );

	const [ showRevisions, setShowRevisions ] = useState( false );
	const [ revisions, setRevisions ] = useState< RevisionItem[] >( [] );
	const [ selectedRev, setSelectedRev ] = useState< RevisionItem | null >( null );
	const [ isLoadingRevs, setIsLoadingRevs ] = useState( false );
	const [ isRestoringRev, setIsRestoringRev ] = useState( false );

	const [ showTrash, setShowTrash ] = useState( false );
	const [ isTrashing, setIsTrashing ] = useState( false );
	const [ copiedShortcode, setCopiedShortcode ] = useState( false );

	const hydrateFromItem = useCallback( ( item: ScriptItem ) => {
		setRecord( item );
		setDraft( {
			title: item.title === '(Untitled)' ? '' : item.title,
			description: item.description || '',
			language: item.language || 'html',
			enabled: item.enabled,
			position: item.position || 'footer',
			scope: item.scope || 'frontend',
			priority: item.priority ?? 10,
			jsMode: item.jsMode || 'inline',
			pages: item.pages || '',
			tags: Array.isArray( item.tags ) ? item.tags : [],
			locked: Boolean( item.locked ),
			conditions: item.conditions || { match: 'all', rules: [] },
			code: item.code || '',
		} );
		setDirty( false );
		setPhpCheckResult( null );
	}, [] );

	useEffect( () => {
		if ( ! snippetId ) {
			setIsLoading( false );
			return;
		}
		let cancelled = false;
		setIsLoading( true );
		setError( null );
		apiFetch( { path: `${ boot.restBase }/scripts/${ snippetId }` } )
			.then( ( data ) => {
				if ( ! cancelled ) {
					hydrateFromItem( data as ScriptItem );
				}
			} )
			.catch( ( err ) => {
				if ( ! cancelled ) {
					setError(
						err instanceof Error
							? err.message
							: __( 'Could not load snippet.', 'alkamy-code-and-file-manager' )
					);
				}
			} )
			.finally( () => {
				if ( ! cancelled ) {
					setIsLoading( false );
				}
			} );
		return () => {
			cancelled = true;
		};
	}, [ boot.restBase, hydrateFromItem, snippetId ] );

	const updateDraft = useCallback(
		< K extends keyof ScriptDraft >( key: K, val: ScriptDraft[ K ] ) => {
			setDraft( ( prev ) => ( { ...prev, [ key ]: val } ) );
			setDirty( true );
			if ( key === 'code' || key === 'language' ) {
				setPhpCheckResult( null );
			}
		},
		[]
	);

	const handleLanguageChange = ( nextLang: SnippetLanguage ) => {
		setDraft( ( prev ) => {
			const isStarterOnly = Object.values( STARTERS ).some(
				( s ) => prev.code.trim() === s.trim() || prev.code.trim() === ''
			);
			const nextScope: SnippetScope =
				nextLang === 'php'
					? 'everywhere'
					: prev.position === 'admin_head' || prev.position === 'admin_footer'
						? 'admin'
						: 'frontend';
			return {
				...prev,
				language: nextLang,
				scope: nextScope,
				code: isStarterOnly ? STARTERS[ nextLang ] : prev.code,
			};
		} );
		setDirty( true );
		setPhpCheckResult( null );
	};

	const handleCheckPhp = useCallback( async () => {
		setIsCheckingPhp( true );
		setPhpCheckResult( null );
		try {
			const res = ( await apiFetch( {
				path: `${ boot.restBase }/scripts/validate-php`,
				method: 'POST',
				data: { code: draft.code, isFullFile: false },
			} ) ) as { valid: boolean; message: string; line: number };
			setPhpCheckResult( res );
		} catch ( err ) {
			setError(
				err instanceof Error
					? err.message
					: __( 'PHP validation failed.', 'alkamy-code-and-file-manager' )
			);
		} finally {
			setIsCheckingPhp( false );
		}
	}, [ boot.restBase, draft.code ] );

	const handleSave = useCallback( async () => {
		if ( ! draft.title.trim() ) {
			setError( __( 'Enter a snippet name before saving.', 'alkamy-code-and-file-manager' ) );
			return;
		}
		if ( draft.enabled && ! draft.code.trim() ) {
			setError( __( 'Add code before enabling this snippet.', 'alkamy-code-and-file-manager' ) );
			return;
		}
		setIsSaving( true );
		setError( null );
		setNotice( null );
		try {
			if ( isNew ) {
				const created = ( await apiFetch( {
					path: `${ boot.restBase }/scripts`,
					method: 'POST',
					data: draft,
				} ) ) as ScriptItem;
				const newId = Number( created.id );
				setSnippetId( newId );
				hydrateFromItem( created );
				setNotice( __( 'Snippet created and materialised to disk.', 'alkamy-code-and-file-manager' ) );
				window.history.replaceState(
					null,
					'',
					`${ boot.urls.editor }&id=${ newId }`
				);
			} else if ( record ) {
				const willPublish = record.postStatus !== 'publish' && draft.enabled;
				const updated = ( await apiFetch( {
					path: `${ boot.restBase }/scripts/${ record.id }`,
					method: 'PUT',
					data: {
						...draft,
						...( willPublish ? { publish: true } : {} ),
						version: record.version,
					},
				} ) ) as ScriptItem;
				hydrateFromItem( updated );
				setNotice( __( 'Snippet saved.', 'alkamy-code-and-file-manager' ) );
			}
		} catch ( err ) {
			setError(
				err instanceof Error
					? err.message
					: __( 'Could not save snippet.', 'alkamy-code-and-file-manager' )
			);
		} finally {
			setIsSaving( false );
		}
	}, [ boot.restBase, boot.urls.editor, draft, hydrateFromItem, isNew, record ] );

	const handleRunOnce = async () => {
		if ( ! record ) {
			return;
		}
		if ( dirty ) {
			setError( __( 'Save your changes before running this snippet.', 'alkamy-code-and-file-manager' ) );
			return;
		}
		setIsRunningOnce( true );
		setRunOutput( null );
		setError( null );
		try {
			const res = ( await apiFetch( {
				path: `${ boot.restBase }/scripts/${ record.id }/run-once`,
				method: 'POST',
			} ) ) as { ok: boolean; output: string; error: string };
			setRunOutput( res );
		} catch ( err ) {
			setError(
				err instanceof Error
					? err.message
					: __( 'Snippet execution failed.', 'alkamy-code-and-file-manager' )
			);
		} finally {
			setIsRunningOnce( false );
		}
	};

	const handleClearError = async () => {
		if ( ! record ) {
			return;
		}
		try {
			const res = ( await apiFetch( {
				path: `${ boot.restBase }/scripts/${ record.id }/clear-error`,
				method: 'POST',
			} ) ) as { ok: boolean; script: ScriptItem | null };
			if ( res.script ) {
				hydrateFromItem( res.script );
			}
			setNotice( __( 'Circuit breaker error cleared.', 'alkamy-code-and-file-manager' ) );
		} catch ( err ) {
			setError(
				err instanceof Error ? err.message : __( 'Could not clear error.', 'alkamy-code-and-file-manager' )
			);
		}
	};

	const openRevisions = async () => {
		if ( ! record ) {
			return;
		}
		setShowRevisions( true );
		setIsLoadingRevs( true );
		try {
			const data = ( await apiFetch( {
				path: `${ boot.restBase }/scripts/${ record.id }/revisions`,
			} ) ) as RevisionItem[];
			setRevisions( Array.isArray( data ) ? data : [] );
			setSelectedRev( Array.isArray( data ) && data[ 0 ] ? data[ 0 ] : null );
		} catch ( err ) {
			setError(
				err instanceof Error
					? err.message
					: __( 'Could not load revisions.', 'alkamy-code-and-file-manager' )
			);
		} finally {
			setIsLoadingRevs( false );
		}
	};

	const handleRestoreRevision = async () => {
		if ( ! record || ! selectedRev ) {
			return;
		}
		setIsRestoringRev( true );
		try {
			const updated = ( await apiFetch( {
				path: `${ boot.restBase }/scripts/${ record.id }/revisions/${ selectedRev.id }/restore`,
				method: 'POST',
			} ) ) as ScriptItem;
			hydrateFromItem( updated );
			setShowRevisions( false );
			setNotice( __( 'Revision restored.', 'alkamy-code-and-file-manager' ) );
		} catch ( err ) {
			setError(
				err instanceof Error
					? err.message
					: __( 'Could not restore revision.', 'alkamy-code-and-file-manager' )
			);
		} finally {
			setIsRestoringRev( false );
		}
	};

	const handleTrash = async () => {
		if ( ! record ) {
			return;
		}
		setIsTrashing( true );
		try {
			await apiFetch( {
				path: `${ boot.restBase }/scripts/${ record.id }`,
				method: 'DELETE',
			} );
			window.location.assign( boot.urls.snippets );
		} catch ( err ) {
			setError(
				err instanceof Error
					? err.message
					: __( 'Could not move snippet to Trash.', 'alkamy-code-and-file-manager' )
			);
			setIsTrashing( false );
		}
	};

	const addTag = () => {
		const parts = tagInput
			.split( ',' )
			.map( ( s ) => s.trim() )
			.filter( Boolean );
		if ( ! parts.length ) {
			return;
		}
		const merged = Array.from( new Set( [ ...draft.tags, ...parts ] ) );
		updateDraft( 'tags', merged );
		setTagInput( '' );
	};

	const removeTag = ( tag: string ) => {
		updateDraft(
			'tags',
			draft.tags.filter( ( t ) => t !== tag )
		);
	};

	const addConditionRule = () => {
		updateDraft( 'conditions', {
			...draft.conditions,
			rules: [ ...draft.conditions.rules, defaultRuleFor( 'url_path' ) ],
		} );
	};

	const updateConditionRule = ( index: number, patch: Partial< ConditionRule > ) => {
		const next = draft.conditions.rules.map( ( rule, i ) => {
			if ( i !== index ) {
				return rule;
			}
			if ( patch.type && patch.type !== rule.type ) {
				return defaultRuleFor( patch.type );
			}
			return { ...rule, ...patch };
		} );
		updateDraft( 'conditions', { ...draft.conditions, rules: next } );
	};

	const removeConditionRule = ( index: number ) => {
		updateDraft( 'conditions', {
			...draft.conditions,
			rules: draft.conditions.rules.filter( ( _, i ) => i !== index ),
		} );
	};

	const selectedLanguage =
		LANGUAGE_OPTIONS.find( ( o ) => o.key === draft.language ) ?? LANGUAGE_OPTIONS[ 0 ];
	const selectedPosition =
		POSITION_OPTIONS.find( ( o ) => o.key === draft.position ) ?? POSITION_OPTIONS[ 2 ];
	const selectedScope =
		PHP_SCOPE_OPTIONS.find( ( o ) => o.key === draft.scope ) ?? PHP_SCOPE_OPTIONS[ 0 ];
	const selectedJsMode =
		JS_MODE_OPTIONS.find( ( o ) => o.key === draft.jsMode ) ?? JS_MODE_OPTIONS[ 0 ];

	const diffLines = useMemo( () => {
		if ( ! selectedRev ) {
			return [];
		}
		return buildLineDiff( selectedRev.code, draft.code );
	}, [ draft.code, selectedRev ] );

	const isLocked = Boolean( record?.locked && draft.locked );

	return (
		<div className="alkamy-cfm-shell alkamy-cfm-shell--editor">
			<Page
				breadcrumbs={
					<div className="alkamy-cfm-breadcrumbs">
						<a href={ boot.urls.snippets } className="alkamy-cfm-breadcrumbs__link">
							{ __( 'Code & File Manager', 'alkamy-code-and-file-manager' ) }
						</a>
						<span className="alkamy-cfm-breadcrumbs__sep" aria-hidden="true">
							/
						</span>
						<h1 className="alkamy-cfm-breadcrumbs__current">
							{ isNew
								? __( 'New Snippet', 'alkamy-code-and-file-manager' )
								: record?.title || __( 'Edit Snippet', 'alkamy-code-and-file-manager' ) }
						</h1>
					</div>
				}
				badges={
					<div className="alkamy-cfm-badge-group">
						<span
							className={ `alkamy-cfm-badge ${
								draft.enabled ? 'alkamy-cfm-badge--active' : 'alkamy-cfm-badge--neutral'
							}` }
						>
							{ draft.enabled
								? __( 'Enabled', 'alkamy-code-and-file-manager' )
								: __( 'Disabled', 'alkamy-code-and-file-manager' ) }
						</span>
						{ isLocked && (
							<span className="alkamy-cfm-badge alkamy-cfm-badge--warn">
								{ __( 'Locked', 'alkamy-code-and-file-manager' ) }
							</span>
						) }
						{ record?.error && (
							<span className="alkamy-cfm-badge alkamy-cfm-badge--error">
								{ __( 'Circuit breaker tripped', 'alkamy-code-and-file-manager' ) }
							</span>
						) }
					</div>
				}
				actions={
					<div className="alkamy-cfm-header-actions">
						{ dirty && (
							<span className="alkamy-cfm-save-state">
								{ __( 'Unsaved changes', 'alkamy-code-and-file-manager' ) }
							</span>
						) }
						{ boot.canWrite && (
							<Button
								variant="primary"
								size="compact"
								onClick={ () => void handleSave() }
								isBusy={ isSaving }
								disabled={ isSaving || isLocked }
							>
								{ isNew
									? __( 'Create Snippet', 'alkamy-code-and-file-manager' )
									: __( 'Save Snippet', 'alkamy-code-and-file-manager' ) }
							</Button>
						) }
						<DropdownMenu
							icon={ moreVertical }
							label={ __( 'More actions', 'alkamy-code-and-file-manager' ) }
							toggleProps={ { size: 'compact' } }
						>
							{ ( { onClose } ) => (
								<>
									{ ! isNew && record && (
										<MenuGroup label={ __( 'Snippet', 'alkamy-code-and-file-manager' ) }>
											<MenuItem
												onClick={ () => {
													onClose();
													void openRevisions();
												} }
											>
												{ sprintf(
													/* translators: %d: revision count */
													__( 'Revisions (%d)', 'alkamy-code-and-file-manager' ),
													record.revisionsCount
												) }
											</MenuItem>
											{ draft.language === 'php' && boot.canWrite && (
												<MenuItem
													onClick={ () => {
														onClose();
														void handleRunOnce();
													} }
												>
													{ __( 'Run PHP once now', 'alkamy-code-and-file-manager' ) }
												</MenuItem>
											) }
											{ ! isLocked && boot.canWrite && (
												<MenuItem
													isDestructive
													onClick={ () => {
														onClose();
														setShowTrash( true );
													} }
												>
													{ __( 'Move to Trash', 'alkamy-code-and-file-manager' ) }
												</MenuItem>
											) }
										</MenuGroup>
									) }
									<MenuGroup label={ __( 'Navigation', 'alkamy-code-and-file-manager' ) }>
										<MenuItem
											onClick={ () => {
												onClose();
												window.location.assign( boot.urls.snippets );
											} }
										>
											{ __( 'Back to Snippets', 'alkamy-code-and-file-manager' ) }
										</MenuItem>
										<MenuItem
											onClick={ () => {
												onClose();
												window.location.assign( boot.urls.files );
											} }
										>
											{ __( 'Open File Editor', 'alkamy-code-and-file-manager' ) }
										</MenuItem>
									</MenuGroup>
								</>
							) }
						</DropdownMenu>
					</div>
				}
			>
				<ScreenTabs boot={ boot } active="editor" />

				{ isLoading ? (
					<div className="alkamy-cfm-loading">
						<Spinner />
					</div>
				) : (
					<div className="alkamy-cfm-workspace">
						<div className="alkamy-cfm-workspace__main">
							{ ( error || notice || record?.error || isLocked ) && (
								<div className="alkamy-cfm-editor-notices">
									{ isLocked && (
										<Notice status="warning" isDismissible={ false }>
											{ __(
												'This snippet is locked. Toggle off "Lock snippet" in the sidebar to make changes.',
												'alkamy-code-and-file-manager'
											) }
										</Notice>
									) }
									{ record?.error && (
										<Notice status="error" isDismissible={ false }>
											<div className="alkamy-cfm-cb-notice">
												<div>
													<strong>
														{ __(
															'Disabled by circuit breaker:',
															'alkamy-code-and-file-manager'
														) }
													</strong>{ ' ' }
													<code>
														{ record.error.message }
														{ record.error.line
															? ` (line ${ record.error.line })`
															: '' }
													</code>
												</div>
												{ boot.canWrite && (
													<Button
														size="compact"
														variant="secondary"
														onClick={ () => void handleClearError() }
													>
														{ __( 'Clear error', 'alkamy-code-and-file-manager' ) }
													</Button>
												) }
											</div>
										</Notice>
									) }
									{ error && (
										<Notice status="error" onRemove={ () => setError( null ) }>
											{ error }
										</Notice>
									) }
									{ notice && (
										<Notice status="success" onRemove={ () => setNotice( null ) }>
											{ notice }
										</Notice>
									) }
								</div>
							) }

							<div className="alkamy-cfm-editor-identity">
								<TextControl
									label={ __( 'Snippet name', 'alkamy-code-and-file-manager' ) }
									value={ draft.title }
									onChange={ ( val ) => updateDraft( 'title', val ) }
									placeholder={ __( 'e.g. GTM Container, Checkout Notice, Custom Shortcode…', 'alkamy-code-and-file-manager' ) }
									disabled={ isLocked || ! boot.canWrite }
									__next40pxDefaultSize
									__nextHasNoMarginBottom
								/>
								<TextControl
									label={ __( 'Description (optional)', 'alkamy-code-and-file-manager' ) }
									value={ draft.description }
									onChange={ ( val ) => updateDraft( 'description', val ) }
									placeholder={ __( 'Brief note on what this snippet does and why it exists', 'alkamy-code-and-file-manager' ) }
									disabled={ isLocked || ! boot.canWrite }
									__next40pxDefaultSize
									__nextHasNoMarginBottom
								/>
							</div>

							{ draft.language === 'php' && (
								<div className="alkamy-cfm-php-hint">
									<span>
										{ __(
											'Write PHP without the opening <?php tag. Syntax is checked before save and protected by the fatal-error circuit breaker.',
											'alkamy-code-and-file-manager'
										) }
									</span>
									<Button
										size="compact"
										variant="secondary"
										isBusy={ isCheckingPhp }
										disabled={ isCheckingPhp }
										onClick={ () => void handleCheckPhp() }
									>
										{ __( 'Check PHP syntax', 'alkamy-code-and-file-manager' ) }
									</Button>
								</div>
							) }

							{ phpCheckResult && (
								<Notice
									status={ phpCheckResult.valid ? 'success' : 'error' }
									onRemove={ () => setPhpCheckResult( null ) }
								>
									{ phpCheckResult.valid
										? __( 'PHP syntax is valid.', 'alkamy-code-and-file-manager' )
										: sprintf(
												/* translators: 1: line number, 2: message */
												__( 'Syntax error on line %1$d: %2$s', 'alkamy-code-and-file-manager' ),
												phpCheckResult.line,
												phpCheckResult.message
										  ) }
								</Notice>
							) }

							<CodeMirrorEditor
								value={ draft.code }
								language={ draft.language }
								onChange={ ( val ) => updateDraft( 'code', val ) }
								onSave={ () => {
									if ( boot.canWrite && ! isLocked && ! isSaving ) {
										void handleSave();
									}
								} }
								readOnly={ isLocked || ! boot.canWrite }
								minHeight="480px"
								label={
									record?.filePath
										? `alkamy-code-snippets/${ record.filePath }`
										: __( 'Unsaved snippet (Cmd/Ctrl+S to save)', 'alkamy-code-and-file-manager' )
								}
							/>

							{ runOutput && (
								<div className="alkamy-cfm-run-output">
									<div className="alkamy-cfm-run-output__head">
										<strong>
											{ runOutput.ok
												? __( 'Run Once Output', 'alkamy-code-and-file-manager' )
												: __( 'Run Once Failed', 'alkamy-code-and-file-manager' ) }
										</strong>
										<Button
											size="small"
											variant="tertiary"
											onClick={ () => setRunOutput( null ) }
										>
											{ __( 'Dismiss', 'alkamy-code-and-file-manager' ) }
										</Button>
									</div>
									<pre className="alkamy-cfm-run-output__body">
										{ runOutput.ok
											? runOutput.output || __( '(Completed with no echoed output)', 'alkamy-code-and-file-manager' )
											: runOutput.error }
									</pre>
								</div>
							) }
						</div>

						<aside className="alkamy-cfm-workspace__sidebar">
							<div className="alkamy-cfm-workspace__sidebar-inner">
								<section className="alkamy-cfm-side-group">
									<h2 className="alkamy-cfm-side-heading">
										{ __( 'Status & Safety', 'alkamy-code-and-file-manager' ) }
									</h2>
									<ToggleControl
										label={ __( 'Enable snippet', 'alkamy-code-and-file-manager' ) }
										checked={ draft.enabled }
										disabled={ isLocked || ! boot.canWrite }
										onChange={ ( checked ) => updateDraft( 'enabled', checked ) }
										__nextHasNoMarginBottom
									/>
									<ToggleControl
										label={ __( 'Lock snippet against accidental edits', 'alkamy-code-and-file-manager' ) }
										checked={ draft.locked }
										disabled={ ! boot.canWrite }
										onChange={ ( checked ) => updateDraft( 'locked', checked ) }
										__nextHasNoMarginBottom
									/>
									{ ! isNew && draft.language === 'php' && draft.scope === 'run_once' && boot.canWrite && (
										<Button
											variant="secondary"
											size="compact"
											isBusy={ isRunningOnce }
											disabled={ isRunningOnce || dirty }
											onClick={ () => void handleRunOnce() }
										>
											{ __( 'Run PHP snippet once', 'alkamy-code-and-file-manager' ) }
										</Button>
									) }
								</section>

								<section className="alkamy-cfm-side-group">
									<h2 className="alkamy-cfm-side-heading">
										{ __( 'Execution', 'alkamy-code-and-file-manager' ) }
									</h2>
									<CustomSelectControl
										__next40pxDefaultSize
										label={ __( 'Code type', 'alkamy-code-and-file-manager' ) }
										options={ LANGUAGE_OPTIONS }
										value={ selectedLanguage }
										onChange={ ( { selectedItem } ) => {
											if ( selectedItem && ! isLocked && boot.canWrite ) {
												handleLanguageChange( selectedItem.key );
											}
										} }
									/>

									{ draft.language === 'php' ? (
										<CustomSelectControl
											__next40pxDefaultSize
											label={ __( 'PHP scope', 'alkamy-code-and-file-manager' ) }
											options={ PHP_SCOPE_OPTIONS }
											value={ selectedScope }
											onChange={ ( { selectedItem } ) => {
												if ( selectedItem && ! isLocked && boot.canWrite ) {
													updateDraft( 'scope', selectedItem.key );
												}
											} }
										/>
									) : (
										<CustomSelectControl
											__next40pxDefaultSize
											label={ __( 'Placement', 'alkamy-code-and-file-manager' ) }
											options={ POSITION_OPTIONS }
											value={ selectedPosition }
											onChange={ ( { selectedItem } ) => {
												if ( selectedItem && ! isLocked && boot.canWrite ) {
													const pos = selectedItem.key;
													const nextScope: SnippetScope =
														pos === 'admin_head' || pos === 'admin_footer'
															? 'admin'
															: 'frontend';
													setDraft( ( prev ) => ( {
														...prev,
														position: pos,
														scope: nextScope,
													} ) );
													setDirty( true );
												}
											} }
										/>
									) }

									{ draft.language === 'js' && (
										<CustomSelectControl
											__next40pxDefaultSize
											label={ __( 'JavaScript loading mode', 'alkamy-code-and-file-manager' ) }
											options={ JS_MODE_OPTIONS }
											value={ selectedJsMode }
											onChange={ ( { selectedItem } ) => {
												if ( selectedItem && ! isLocked && boot.canWrite ) {
													updateDraft( 'jsMode', selectedItem.key );
												}
											} }
										/>
									) }

									<TextControl
										label={ __( 'Priority', 'alkamy-code-and-file-manager' ) }
										type="number"
										value={ String( draft.priority ) }
										onChange={ ( val ) =>
											updateDraft( 'priority', Number.parseInt( val || '10', 10 ) || 10 )
										}
										help={ __( 'Lower numbers run first.', 'alkamy-code-and-file-manager' ) }
										disabled={ isLocked || ! boot.canWrite }
										__next40pxDefaultSize
										__nextHasNoMarginBottom
									/>

									{ ! isNew && record && ( draft.position === 'shortcode' || draft.language === 'html' ) && (
										<div className="alkamy-cfm-shortcode-box">
											<span className="alkamy-cfm-shortcode-box__label">
												{ __( 'Shortcode', 'alkamy-code-and-file-manager' ) }
											</span>
											<div className="alkamy-cfm-shortcode-box__row">
												<code>{ record.shortcode }</code>
												<Button
													size="small"
													variant="secondary"
													onClick={ async () => {
														try {
															await navigator.clipboard.writeText( record.shortcode );
															setCopiedShortcode( true );
															window.setTimeout( () => setCopiedShortcode( false ), 1500 );
														} catch {
															// Ignore clipboard errors.
														}
													} }
												>
													{ copiedShortcode
														? __( 'Copied', 'alkamy-code-and-file-manager' )
														: __( 'Copy', 'alkamy-code-and-file-manager' ) }
												</Button>
											</div>
										</div>
									) }
								</section>

								<section className="alkamy-cfm-side-group">
									<h2 className="alkamy-cfm-side-heading">
										{ __( 'Tags', 'alkamy-code-and-file-manager' ) }
									</h2>
									<div className="alkamy-cfm-tag-input-row">
										<TextControl
											label={ __( 'Add tag', 'alkamy-code-and-file-manager' ) }
											hideLabelFromVision
											placeholder={ __( 'e.g. tracking, checkout, seo', 'alkamy-code-and-file-manager' ) }
											value={ tagInput }
											onChange={ setTagInput }
											onKeyDown={ ( e ) => {
												if ( e.key === 'Enter' ) {
													e.preventDefault();
													addTag();
												}
											} }
											disabled={ isLocked || ! boot.canWrite }
											__next40pxDefaultSize
											__nextHasNoMarginBottom
										/>
										<Button
											size="compact"
											variant="secondary"
											onClick={ addTag }
											disabled={ isLocked || ! boot.canWrite || ! tagInput.trim() }
										>
											{ __( 'Add', 'alkamy-code-and-file-manager' ) }
										</Button>
									</div>
									{ draft.tags.length > 0 && (
										<div className="alkamy-cfm-tags-inline">
											{ draft.tags.map( ( tag ) => (
												<span key={ tag } className="alkamy-cfm-tag alkamy-cfm-tag--removable">
													{ tag }
													{ ! isLocked && boot.canWrite && (
														<button
															type="button"
															className="alkamy-cfm-tag__remove"
															aria-label={ sprintf(
																/* translators: %s: tag name */
																__( 'Remove tag %s', 'alkamy-code-and-file-manager' ),
																tag
															) }
															onClick={ () => removeTag( tag ) }
														>
															×
														</button>
													) }
												</span>
											) ) }
										</div>
									) }
								</section>

								<section className="alkamy-cfm-side-group">
									<h2 className="alkamy-cfm-side-heading">
										{ __( 'Targeting & Conditions', 'alkamy-code-and-file-manager' ) }
									</h2>
									<TextControl
										label={ __( 'Specific Page IDs (optional)', 'alkamy-code-and-file-manager' ) }
										value={ draft.pages }
										onChange={ ( val ) => updateDraft( 'pages', val ) }
										placeholder={ __( 'e.g. 12, 48, 105', 'alkamy-code-and-file-manager' ) }
										help={ __(
											'Comma-separated positive IDs. Leave blank for sitewide.',
											'alkamy-code-and-file-manager'
										) }
										disabled={ isLocked || ! boot.canWrite }
										__next40pxDefaultSize
										__nextHasNoMarginBottom
									/>

									<div className="alkamy-cfm-cond-header">
										<span className="alkamy-cfm-cond-label">
											{ __( 'Conditional logic', 'alkamy-code-and-file-manager' ) }
										</span>
										{ draft.conditions.rules.length > 1 && (
											<div className="alkamy-cfm-cond-match">
												<Button
													size="small"
													variant={ draft.conditions.match === 'all' ? 'primary' : 'tertiary' }
													onClick={ () =>
														updateDraft( 'conditions', {
															...draft.conditions,
															match: 'all',
														} )
													}
													disabled={ isLocked || ! boot.canWrite }
												>
													{ __( 'Match ALL', 'alkamy-code-and-file-manager' ) }
												</Button>
												<Button
													size="small"
													variant={ draft.conditions.match === 'any' ? 'primary' : 'tertiary' }
													onClick={ () =>
														updateDraft( 'conditions', {
															...draft.conditions,
															match: 'any',
														} )
													}
													disabled={ isLocked || ! boot.canWrite }
												>
													{ __( 'Match ANY', 'alkamy-code-and-file-manager' ) }
												</Button>
											</div>
										) }
									</div>

									{ draft.conditions.rules.map( ( rule, idx ) => {
										const typeOpt =
											CONDITION_TYPES.find( ( t ) => t.key === rule.type ) ??
											CONDITION_TYPES[ 0 ];
										const ops = OPERATORS_BY_TYPE[ rule.type ] ?? [];
										const opOpt =
											ops.find( ( o ) => o.key === rule.operator ) ?? ops[ 0 ];

										return (
											<div key={ idx } className="alkamy-cfm-cond-rule">
												<div className="alkamy-cfm-cond-rule__top">
													<CustomSelectControl
														__next40pxDefaultSize
														label={ __( 'Rule', 'alkamy-code-and-file-manager' ) }
														options={ CONDITION_TYPES }
														value={ typeOpt }
														onChange={ ( { selectedItem } ) => {
															if ( selectedItem && ! isLocked && boot.canWrite ) {
																updateConditionRule( idx, {
																	type: selectedItem.key,
																} );
															}
														} }
													/>
													<Button
														size="small"
														isDestructive
														variant="tertiary"
														onClick={ () => removeConditionRule( idx ) }
														disabled={ isLocked || ! boot.canWrite }
														aria-label={ __( 'Remove condition rule', 'alkamy-code-and-file-manager' ) }
													>
														{ __( 'Remove', 'alkamy-code-and-file-manager' ) }
													</Button>
												</div>

												<CustomSelectControl
													__next40pxDefaultSize
													label={ __( 'Operator', 'alkamy-code-and-file-manager' ) }
													options={ ops }
													value={ opOpt }
													onChange={ ( { selectedItem } ) => {
														if ( selectedItem && ! isLocked && boot.canWrite ) {
															updateConditionRule( idx, {
																operator: selectedItem.key,
															} );
														}
													} }
												/>

												{ rule.type === 'wc_page' ? (
													<CustomSelectControl
														__next40pxDefaultSize
														label={ __( 'WooCommerce page', 'alkamy-code-and-file-manager' ) }
														options={ WC_PAGE_OPTIONS }
														value={
															WC_PAGE_OPTIONS.find( ( o ) => o.key === rule.value ) ??
															WC_PAGE_OPTIONS[ 0 ]
														}
														onChange={ ( { selectedItem } ) => {
															if ( selectedItem && ! isLocked && boot.canWrite ) {
																updateConditionRule( idx, { value: selectedItem.key } );
															}
														} }
													/>
												) : rule.type === 'user_logged_in' ? (
													<CustomSelectControl
														__next40pxDefaultSize
														label={ __( 'State', 'alkamy-code-and-file-manager' ) }
														options={ [
															{ key: 'yes', name: __( 'Logged in', 'alkamy-code-and-file-manager' ) },
															{ key: 'no', name: __( 'Logged out', 'alkamy-code-and-file-manager' ) },
														] }
														value={
															rule.value === 'no'
																? { key: 'no', name: __( 'Logged out', 'alkamy-code-and-file-manager' ) }
																: { key: 'yes', name: __( 'Logged in', 'alkamy-code-and-file-manager' ) }
														}
														onChange={ ( { selectedItem } ) => {
															if ( selectedItem && ! isLocked && boot.canWrite ) {
																updateConditionRule( idx, { value: selectedItem.key } );
															}
														} }
													/>
												) : rule.type === 'device' ? (
													<CustomSelectControl
														__next40pxDefaultSize
														label={ __( 'Device', 'alkamy-code-and-file-manager' ) }
														options={ [
															{ key: 'mobile', name: __( 'Mobile', 'alkamy-code-and-file-manager' ) },
															{ key: 'desktop', name: __( 'Desktop', 'alkamy-code-and-file-manager' ) },
														] }
														value={
															rule.value === 'desktop'
																? { key: 'desktop', name: __( 'Desktop', 'alkamy-code-and-file-manager' ) }
																: { key: 'mobile', name: __( 'Mobile', 'alkamy-code-and-file-manager' ) }
														}
														onChange={ ( { selectedItem } ) => {
															if ( selectedItem && ! isLocked && boot.canWrite ) {
																updateConditionRule( idx, { value: selectedItem.key } );
															}
														} }
													/>
												) : (
													<TextControl
														label={ __( 'Value', 'alkamy-code-and-file-manager' ) }
														value={ rule.value }
														onChange={ ( val ) => updateConditionRule( idx, { value: val } ) }
														placeholder={
															rule.type === 'url_path'
																? '/checkout'
																: rule.type === 'post_type'
																	? 'page, product'
																	: rule.type === 'user_role'
																		? 'administrator, shop_manager'
																		: rule.type === 'schedule'
																			? '2026-12-31T23:59Z'
																			: '12, 34'
														}
														disabled={ isLocked || ! boot.canWrite }
														__next40pxDefaultSize
														__nextHasNoMarginBottom
													/>
												) }
											</div>
										);
									} ) }

									<Button
										size="compact"
										variant="secondary"
										onClick={ addConditionRule }
										disabled={ isLocked || ! boot.canWrite }
									>
										{ __( 'Add condition rule', 'alkamy-code-and-file-manager' ) }
									</Button>
								</section>
							</div>
						</aside>
					</div>
				) }
			</Page>

			<PluginFooter version={ boot.version } />

			{ showRevisions && (
				<Modal
					title={ __( 'Revision History', 'alkamy-code-and-file-manager' ) }
					onRequestClose={ () => setShowRevisions( false ) }
					className="alkamy-cfm-modal alkamy-cfm-modal--wide"
				>
					{ isLoadingRevs ? (
						<div className="alkamy-cfm-loading">
							<Spinner />
						</div>
					) : revisions.length === 0 ? (
						<p>{ __( 'No revisions recorded yet.', 'alkamy-code-and-file-manager' ) }</p>
					) : (
						<div className="alkamy-cfm-revisions">
							<div className="alkamy-cfm-revisions__list">
								{ revisions.map( ( rev ) => (
									<button
										key={ rev.id }
										type="button"
										className={ `alkamy-cfm-revisions__item ${
											selectedRev?.id === rev.id ? 'is-selected' : ''
										}` }
										onClick={ () => setSelectedRev( rev ) }
									>
										<div className="alkamy-cfm-revisions__time">
											{ new Date( rev.timestamp ).toLocaleString() }
										</div>
										<div className="alkamy-cfm-revisions__meta">
											{ rev.author_name }
											{ rev.note ? ` · ${ rev.note }` : '' }
										</div>
									</button>
								) ) }
							</div>
							<div className="alkamy-cfm-revisions__diff">
								{ selectedRev && (
									<>
										<div className="alkamy-cfm-revisions__diff-head">
											<span>
												{ sprintf(
													/* translators: %s: timestamp */
													__( 'Comparing revision from %s against current draft', 'alkamy-code-and-file-manager' ),
													new Date( selectedRev.timestamp ).toLocaleString()
												) }
											</span>
											{ boot.canWrite && ! isLocked && (
												<Button
													size="compact"
													variant="primary"
													isBusy={ isRestoringRev }
													disabled={ isRestoringRev }
													onClick={ () => void handleRestoreRevision() }
												>
													{ __( 'Restore this revision', 'alkamy-code-and-file-manager' ) }
												</Button>
											) }
										</div>
										<pre className="alkamy-cfm-diff">
											{ diffLines.map( ( line, idx ) => (
												<div
													key={ idx }
													className={ `alkamy-cfm-diff__line alkamy-cfm-diff__line--${ line.kind }` }
												>
													<span className="alkamy-cfm-diff__sigil">
														{ line.kind === 'add' ? '+' : line.kind === 'del' ? '-' : ' ' }
													</span>
													<span>{ line.text }</span>
												</div>
											) ) }
										</pre>
									</>
								) }
							</div>
						</div>
					) }
				</Modal>
			) }

			{ showTrash && record && (
				<Modal
					title={ __( 'Move snippet to Trash?', 'alkamy-code-and-file-manager' ) }
					onRequestClose={ () => ! isTrashing && setShowTrash( false ) }
				>
					<p>
						{ sprintf(
							/* translators: %s: snippet title */
							__( '"%s" will stop running immediately and move to Trash.', 'alkamy-code-and-file-manager' ),
							record.title
						) }
					</p>
					<div className="alkamy-cfm-modal__footer">
						<Button
							variant="tertiary"
							onClick={ () => setShowTrash( false ) }
							disabled={ isTrashing }
						>
							{ __( 'Cancel', 'alkamy-code-and-file-manager' ) }
						</Button>
						<Button
							variant="primary"
							isDestructive
							isBusy={ isTrashing }
							disabled={ isTrashing }
							onClick={ () => void handleTrash() }
						>
							{ __( 'Move to Trash', 'alkamy-code-and-file-manager' ) }
						</Button>
					</div>
				</Modal>
			) }
		</div>
	);
}
