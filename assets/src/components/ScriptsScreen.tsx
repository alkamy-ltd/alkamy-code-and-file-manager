import { useCallback, useEffect, useMemo, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Page } from '@wordpress/admin-ui';
import { DataViews, filterSortAndPaginate, type View } from '@wordpress/dataviews';
import {
	Button,
	DropdownMenu,
	MenuGroup,
	MenuItem,
	Modal,
	Notice,
	ToggleControl,
} from '@wordpress/components';
import { moreVertical } from '@wordpress/icons';
import { PluginFooter } from './PluginFooter';
import { ScreenTabs } from './ScreenTabs';
import { CodeMirrorEditor } from './CodeMirrorEditor';
import type {
	BootPayload,
	ScriptItem,
	ScriptPosition,
	SnippetLanguage,
} from '../types';

const LANG_LABELS: Record< SnippetLanguage, string > = {
	html: 'HTML',
	css: 'CSS',
	js: 'JS',
	php: 'PHP',
};

const POSITION_LABELS: Record< ScriptPosition, string > = {
	header: __( 'Header', 'alkamy-code-and-file-manager' ),
	body: __( 'Body', 'alkamy-code-and-file-manager' ),
	footer: __( 'Footer', 'alkamy-code-and-file-manager' ),
	admin_head: __( 'Admin Head', 'alkamy-code-and-file-manager' ),
	admin_footer: __( 'Admin Footer', 'alkamy-code-and-file-manager' ),
	shortcode: __( 'Shortcode', 'alkamy-code-and-file-manager' ),
};

const SCOPE_LABELS: Record< string, string > = {
	frontend: __( 'Frontend', 'alkamy-code-and-file-manager' ),
	admin: __( 'Admin', 'alkamy-code-and-file-manager' ),
	everywhere: __( 'Everywhere', 'alkamy-code-and-file-manager' ),
	run_once: __( 'Run once', 'alkamy-code-and-file-manager' ),
};

export function ScriptsScreen( { boot }: { boot: BootPayload } ) {
	const [ items, setItems ] = useState< ScriptItem[] >( [] );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState< string | null >( null );
	const [ notice, setNotice ] = useState< string | null >( null );
	const [ pendingIds, setPendingIds ] = useState< string[] >( [] );
	const savingRef = useRef< Set< string > >( new Set() );

	const [ previewItem, setPreviewItem ] = useState< ScriptItem | null >( null );
	const [ trashTarget, setTrashTarget ] = useState< ScriptItem | null >( null );
	const [ isTrashing, setIsTrashing ] = useState( false );

	const [ view, setView ] = useState< View >( {
		type: 'table',
		page: 1,
		perPage: 20,
		search: '',
		filters: [],
		titleField: 'title',
		fields: [ 'language', 'status', 'placement', 'pagesLabel' ],
		layout: {},
	} );

	const loadScripts = useCallback( async () => {
		setIsLoading( true );
		setError( null );
		try {
			const data = ( await apiFetch( {
				path: `${ boot.restBase }/scripts`,
			} ) ) as ScriptItem[];
			setItems( Array.isArray( data ) ? data : [] );
		} catch ( err ) {
			setError(
				err instanceof Error
					? err.message
					: __( 'Could not load snippets.', 'alkamy-code-and-file-manager' )
			);
		} finally {
			setIsLoading( false );
		}
	}, [ boot.restBase ] );

	useEffect( () => {
		void loadScripts();
	}, [ loadScripts ] );

	const handleToggle = useCallback(
		async ( item: ScriptItem, nextEnabled: boolean ) => {
			if ( savingRef.current.has( item.id ) ) {
				return;
			}
			savingRef.current.add( item.id );
			setPendingIds( Array.from( savingRef.current ) );
			setError( null );
			setNotice( null );
			try {
				const updated = ( await apiFetch( {
					path: `${ boot.restBase }/scripts/${ item.id }`,
					method: 'PUT',
					data: {
						enabled: nextEnabled,
						version: item.version,
					},
				} ) ) as ScriptItem;
				setItems( ( prev ) =>
					prev.map( ( row ) => ( row.id === item.id ? updated : row ) )
				);
			} catch ( err ) {
				setError(
					`${ item.title } — ${
						err instanceof Error
							? err.message
							: __(
									'Could not confirm the change. Reload to check its status.',
									'alkamy-code-and-file-manager'
							  )
					}`
				);
			} finally {
				savingRef.current.delete( item.id );
				setPendingIds( Array.from( savingRef.current ) );
			}
		},
		[ boot.restBase ]
	);

	const handleDuplicate = useCallback(
		async ( item: ScriptItem ) => {
			setError( null );
			setNotice( null );
			try {
				const created = ( await apiFetch( {
					path: `${ boot.restBase }/scripts/${ item.id }/duplicate`,
					method: 'POST',
				} ) ) as ScriptItem;
				setItems( ( prev ) => [ ...prev, created ] );
				setNotice(
					sprintf(
						/* translators: %s: snippet title */
						__( 'Duplicated "%s" (disabled by default).', 'alkamy-code-and-file-manager' ),
						item.title
					)
				);
			} catch ( err ) {
				setError(
					err instanceof Error
						? err.message
						: __( 'Could not duplicate snippet.', 'alkamy-code-and-file-manager' )
				);
			}
		},
		[ boot.restBase ]
	);

	const handleToggleLock = useCallback(
		async ( item: ScriptItem ) => {
			setError( null );
			setNotice( null );
			try {
				const updated = ( await apiFetch( {
					path: `${ boot.restBase }/scripts/${ item.id }`,
					method: 'PUT',
					data: {
						locked: ! item.locked,
						version: item.version,
					},
				} ) ) as ScriptItem;
				setItems( ( prev ) =>
					prev.map( ( row ) => ( row.id === item.id ? updated : row ) )
				);
				setNotice(
					updated.locked
						? sprintf(
								/* translators: %s: snippet title */
								__( 'Locked "%s".', 'alkamy-code-and-file-manager' ),
								updated.title
						  )
						: sprintf(
								/* translators: %s: snippet title */
								__( 'Unlocked "%s".', 'alkamy-code-and-file-manager' ),
								updated.title
						  )
				);
			} catch ( err ) {
				setError(
					err instanceof Error
						? err.message
						: __( 'Could not update lock state.', 'alkamy-code-and-file-manager' )
				);
			}
		},
		[ boot.restBase ]
	);

	const handleExportOne = useCallback(
		async ( item: ScriptItem ) => {
			try {
				const payload = await apiFetch( {
					path: `${ boot.restBase }/export?ids=${ encodeURIComponent( item.id ) }`,
				} );
				const blob = new Blob( [ JSON.stringify( payload, null, 2 ) ], {
					type: 'application/json',
				} );
				const url = URL.createObjectURL( blob );
				const a = document.createElement( 'a' );
				a.href = url;
				a.download = `alkamy-snippet-${ item.slug || item.id }.json`;
				a.click();
				URL.revokeObjectURL( url );
			} catch ( err ) {
				setError(
					err instanceof Error
						? err.message
						: __( 'Could not export snippet.', 'alkamy-code-and-file-manager' )
				);
			}
		},
		[ boot.restBase ]
	);

	const handleConfirmTrash = async () => {
		if ( ! trashTarget ) {
			return;
		}
		setIsTrashing( true );
		setError( null );
		try {
			await apiFetch( {
				path: `${ boot.restBase }/scripts/${ trashTarget.id }`,
				method: 'DELETE',
			} );
			setItems( ( prev ) => prev.filter( ( row ) => row.id !== trashTarget.id ) );
			setNotice(
				sprintf(
					/* translators: %s: snippet title */
					__( 'Moved "%s" to Trash.', 'alkamy-code-and-file-manager' ),
					trashTarget.title
				)
			);
			setTrashTarget( null );
		} catch ( err ) {
			setError(
				err instanceof Error
					? err.message
					: __( 'Could not move snippet to Trash.', 'alkamy-code-and-file-manager' )
			);
		} finally {
			setIsTrashing( false );
		}
	};

	const statusElements = useMemo( () => {
		const values = Array.from(
			new Set( [
				'Enabled',
				'Disabled',
				'Error',
				...items.map( ( row ) => row.status ),
			] )
		);
		return values.map( ( value ) => ( { value, label: value } ) );
	}, [ items ] );

	const allTagElements = useMemo( () => {
		const set = new Set< string >();
		items.forEach( ( row ) => row.tags.forEach( ( t ) => set.add( t ) ) );
		return Array.from( set )
			.sort()
			.map( ( value ) => ( { value, label: value } ) );
	}, [ items ] );

	const fields = useMemo(
		() => [
			{
				id: 'title',
				label: __( 'Snippet', 'alkamy-code-and-file-manager' ),
				enableGlobalSearch: true,
				enableHiding: false,
				getValue: ( { item }: { item: ScriptItem } ) =>
					`${ item.title } ${ item.description }`,
				render: ( { item }: { item: ScriptItem } ) => (
					<div className="alkamy-cfm-title-cell">
						<div className="alkamy-cfm-title-cell__row">
							{ item.editable ? (
								<a href={ item.editorUrl } className="alkamy-cfm-title-link">
									{ item.title }
								</a>
							) : (
								<span>{ item.title }</span>
							) }
							{ item.locked && (
								<span
									className="alkamy-cfm-badge alkamy-cfm-badge--warn"
									title={ __( 'Locked against accidental edits', 'alkamy-code-and-file-manager' ) }
								>
									{ __( 'Locked', 'alkamy-code-and-file-manager' ) }
								</span>
							) }
							{ item.error && (
								<span
									className="alkamy-cfm-badge alkamy-cfm-badge--error"
									title={ item.error.message }
								>
									{ __( 'Circuit breaker', 'alkamy-code-and-file-manager' ) }
								</span>
							) }
						</div>
						{ item.description && (
							<div className="alkamy-cfm-title-cell__desc">{ item.description }</div>
						) }
					</div>
				),
			},
			{
				id: 'language',
				label: __( 'Type', 'alkamy-code-and-file-manager' ),
				elements: ( [ 'html', 'css', 'js', 'php' ] as SnippetLanguage[] ).map(
					( value ) => ( { value, label: LANG_LABELS[ value ] } )
				),
				filterBy: { operators: [ 'is', 'isNot' ] as Array< 'is' | 'isNot' > },
				getValue: ( { item }: { item: ScriptItem } ) => item.language,
				render: ( { item }: { item: ScriptItem } ) => (
					<span
						className={ `alkamy-cfm-badge alkamy-cfm-badge--lang-${ item.language }` }
					>
						{ LANG_LABELS[ item.language ] ?? item.language.toUpperCase() }
					</span>
				),
			},
			{
				id: 'status',
				label: __( 'Status', 'alkamy-code-and-file-manager' ),
				enableHiding: false,
				elements: statusElements,
				filterBy: { operators: [ 'is', 'isNot' ] as Array< 'is' | 'isNot' > },
				getValue: ( { item }: { item: ScriptItem } ) => item.status,
				render: ( { item }: { item: ScriptItem } ) => {
					const isPending = pendingIds.includes( item.id );
					return (
						<ToggleControl
							label={
								isPending
									? __( 'Saving…', 'alkamy-code-and-file-manager' )
									: item.status
							}
							aria-label={ sprintf(
								/* translators: %s: snippet title */
								__( 'Enable %s', 'alkamy-code-and-file-manager' ),
								item.title
							) }
							checked={ item.enabled }
							disabled={ ! item.toggleable || isPending }
							onChange={ ( checked ) => void handleToggle( item, checked ) }
							__nextHasNoMarginBottom
						/>
					);
				},
			},
			{
				id: 'placement',
				label: __( 'Placement', 'alkamy-code-and-file-manager' ),
				elements: (
					Object.keys( POSITION_LABELS ) as ScriptPosition[]
				).map( ( value ) => ( {
					value,
					label: POSITION_LABELS[ value ],
				} ) ),
				filterBy: { operators: [ 'is', 'isNot' ] as Array< 'is' | 'isNot' > },
				getValue: ( { item }: { item: ScriptItem } ) => item.placement,
				render: ( { item }: { item: ScriptItem } ) => (
					<span className="alkamy-cfm-badge alkamy-cfm-badge--neutral">
						{ item.language === 'php'
							? SCOPE_LABELS[ item.scope ] ?? item.scope
							: POSITION_LABELS[ item.placement ] ?? item.placement }
					</span>
				),
			},
			{
				id: 'pagesLabel',
				label: __( 'Targeting', 'alkamy-code-and-file-manager' ),
				enableGlobalSearch: true,
				filterBy: false as const,
				getValue: ( { item }: { item: ScriptItem } ) => item.pagesLabel,
			},
			{
				id: 'tagsLabel',
				label: __( 'Tags', 'alkamy-code-and-file-manager' ),
				enableGlobalSearch: true,
				elements: allTagElements,
				filterBy:
					allTagElements.length > 0
						? { operators: [ 'is', 'isNot' ] as Array< 'is' | 'isNot' > }
						: ( false as const ),
				getValue: ( { item }: { item: ScriptItem } ) =>
					item.tags[ 0 ] ?? '',
				render: ( { item }: { item: ScriptItem } ) =>
					item.tags.length > 0 ? (
						<div className="alkamy-cfm-tags-inline">
							{ item.tags.map( ( tag ) => (
								<span key={ tag } className="alkamy-cfm-tag">
									{ tag }
								</span>
							) ) }
						</div>
					) : (
						<span className="alkamy-cfm-muted">—</span>
					),
			},
			{
				id: 'priority',
				label: __( 'Priority', 'alkamy-code-and-file-manager' ),
				filterBy: false as const,
				getValue: ( { item }: { item: ScriptItem } ) => item.priority,
			},
		],
		[ allTagElements, handleToggle, pendingIds, statusElements ]
	);

	const rowActions = useMemo(
		() => [
			{
				id: 'edit',
				label: __( 'Edit in Code Editor', 'alkamy-code-and-file-manager' ),
				isPrimary: true,
				isEligible: ( item: ScriptItem ) => item.editable,
				callback: ( selected: ScriptItem[] ) => {
					if ( selected[ 0 ] ) {
						window.location.assign( selected[ 0 ].editorUrl );
					}
				},
			},
			{
				id: 'preview',
				label: __( 'Quick preview', 'alkamy-code-and-file-manager' ),
				callback: ( selected: ScriptItem[] ) => {
					if ( selected[ 0 ] ) {
						setPreviewItem( selected[ 0 ] );
					}
				},
			},
			{
				id: 'duplicate',
				label: __( 'Duplicate', 'alkamy-code-and-file-manager' ),
				isEligible: () => boot.canWrite,
				callback: ( selected: ScriptItem[] ) => {
					if ( selected[ 0 ] ) {
						void handleDuplicate( selected[ 0 ] );
					}
				},
			},
			{
				id: 'lock',
				label: __( 'Lock / Unlock', 'alkamy-code-and-file-manager' ),
				isEligible: ( item: ScriptItem ) => item.editable,
				callback: ( selected: ScriptItem[] ) => {
					if ( selected[ 0 ] ) {
						void handleToggleLock( selected[ 0 ] );
					}
				},
			},
			{
				id: 'export',
				label: __( 'Export JSON', 'alkamy-code-and-file-manager' ),
				callback: ( selected: ScriptItem[] ) => {
					if ( selected[ 0 ] ) {
						void handleExportOne( selected[ 0 ] );
					}
				},
			},
			{
				id: 'trash',
				label: __( 'Move to Trash', 'alkamy-code-and-file-manager' ),
				isDestructive: true,
				isEligible: ( item: ScriptItem ) => item.editable && ! item.locked,
				callback: ( selected: ScriptItem[] ) => {
					if ( selected[ 0 ] ) {
						setTrashTarget( selected[ 0 ] );
					}
				},
			},
		],
		[ boot.canWrite, handleDuplicate, handleExportOne, handleToggleLock ]
	);

	const { data, paginationInfo } = useMemo(
		() => filterSortAndPaginate( items, view, fields ),
		[ fields, items, view ]
	);

	const activeCount = useMemo(
		() => items.filter( ( row ) => row.enabled ).length,
		[ items ]
	);

	const trippedCount = useMemo(
		() => items.filter( ( row ) => row.error !== null ).length,
		[ items ]
	);

	return (
		<div className="alkamy-cfm-shell">
			<Page
				title={ __( 'Code & File Manager', 'alkamy-code-and-file-manager' ) }
				subTitle={ __(
					'Manage HTML, CSS, JavaScript, and guarded PHP snippets with conditional targeting and a jailed File Editor.',
					'alkamy-code-and-file-manager'
				) }
				badges={
					<div className="alkamy-cfm-badge-group">
						<span
							className={ `alkamy-cfm-badge ${
								activeCount > 0 ? 'alkamy-cfm-badge--active' : 'alkamy-cfm-badge--neutral'
							}` }
						>
							{ sprintf(
								/* translators: %d: number of enabled snippets */
								_n( '%d active', '%d active', activeCount, 'alkamy-code-and-file-manager' ),
								activeCount
							) }
						</span>
						{ boot.safeMode && (
							<span className="alkamy-cfm-badge alkamy-cfm-badge--warn">
								{ __( 'Safe Mode', 'alkamy-code-and-file-manager' ) }
							</span>
						) }
						{ trippedCount > 0 && (
							<span className="alkamy-cfm-badge alkamy-cfm-badge--error">
								{ sprintf(
									/* translators: %d: tripped PHP snippet count */
									_n( '%d tripped', '%d tripped', trippedCount, 'alkamy-code-and-file-manager' ),
									trippedCount
								) }
							</span>
						) }
					</div>
				}
				actions={
					<div className="alkamy-cfm-header-actions">
						{ boot.canWrite && (
							<Button
								variant="primary"
								size="compact"
								href={ boot.urls.newSnippet }
							>
								{ __( 'New Snippet', 'alkamy-code-and-file-manager' ) }
							</Button>
						) }
						<DropdownMenu
							icon={ moreVertical }
							label={ __( 'More options', 'alkamy-code-and-file-manager' ) }
							toggleProps={ { size: 'compact' } }
						>
							{ ( { onClose } ) => (
								<>
									<MenuGroup label={ __( 'Workspaces', 'alkamy-code-and-file-manager' ) }>
										<MenuItem
											onClick={ () => {
												onClose();
												window.location.assign( boot.urls.files );
											} }
										>
											{ __( 'Open File Editor', 'alkamy-code-and-file-manager' ) }
										</MenuItem>
										<MenuItem
											onClick={ () => {
												onClose();
												window.location.assign( boot.urls.tools );
											} }
										>
											{ __( 'Import / Export & Safety', 'alkamy-code-and-file-manager' ) }
										</MenuItem>
									</MenuGroup>
									{ boot.urls.logs && (
										<MenuGroup label={ __( 'Diagnostics', 'alkamy-code-and-file-manager' ) }>
											<MenuItem
												onClick={ () => {
													onClose();
													window.location.assign( boot.urls.logs );
												} }
											>
												{ __( 'WooCommerce logs', 'alkamy-code-and-file-manager' ) }
											</MenuItem>
										</MenuGroup>
									) }
								</>
							) }
						</DropdownMenu>
					</div>
				}
			>
				<ScreenTabs boot={ boot } active="snippets" />

				{ ( error || notice || ! boot.canWrite || boot.safeMode || trippedCount > 0 ) && (
					<div className="alkamy-cfm-stack-notices">
						{ boot.safeMode && (
							<Notice status="warning" isDismissible={ false }>
								{ __(
									'Safe Mode is active — PHP snippet execution is paused for recovery.',
									'alkamy-code-and-file-manager'
								) }
							</Notice>
						) }
						{ trippedCount > 0 && (
							<Notice status="error" isDismissible={ false }>
								{ sprintf(
									/* translators: %d: tripped snippet count */
									_n(
										'%d PHP snippet was automatically disabled by the fatal-error circuit breaker. Open it to inspect the error and fix it.',
										'%d PHP snippets were automatically disabled by the fatal-error circuit breaker. Open Tools & Safety to inspect them.',
										trippedCount,
										'alkamy-code-and-file-manager'
									),
									trippedCount
								) }
							</Notice>
						) }
						{ ! boot.canWrite && (
							<Notice status="warning" isDismissible={ false }>
								{ __(
									'Read-only view: creating or editing snippets requires unfiltered_html access.',
									'alkamy-code-and-file-manager'
								) }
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

				<div className="alkamy-cfm-content">
					<DataViews
						data={ data }
						fields={ fields }
						view={ view }
						onChangeView={ setView }
						actions={ rowActions }
						paginationInfo={ paginationInfo }
						defaultLayouts={ { table: {} } }
						isLoading={ isLoading }
						getItemId={ ( item: ScriptItem ) => item.id }
					/>
				</div>
			</Page>

			<PluginFooter version={ boot.version } />

			{ previewItem && (
				<Modal
					title={ previewItem.title }
					onRequestClose={ () => setPreviewItem( null ) }
					className="alkamy-cfm-modal alkamy-cfm-modal--wide"
				>
					<div className="alkamy-cfm-preview-meta">
						<span className={ `alkamy-cfm-badge alkamy-cfm-badge--lang-${ previewItem.language }` }>
							{ LANG_LABELS[ previewItem.language ] }
						</span>
						<span className="alkamy-cfm-badge alkamy-cfm-badge--neutral">
							{ previewItem.language === 'php'
								? SCOPE_LABELS[ previewItem.scope ] ?? previewItem.scope
								: POSITION_LABELS[ previewItem.placement ] ?? previewItem.placement }
						</span>
						<span className="alkamy-cfm-muted">{ previewItem.pagesLabel }</span>
					</div>
					<CodeMirrorEditor
						value={ previewItem.code }
						language={ previewItem.language }
						readOnly
						minHeight="320px"
						label={ previewItem.filePath }
					/>
					<div className="alkamy-cfm-modal__footer">
						<Button variant="tertiary" onClick={ () => setPreviewItem( null ) }>
							{ __( 'Close', 'alkamy-code-and-file-manager' ) }
						</Button>
						{ previewItem.editable && (
							<Button variant="primary" href={ previewItem.editorUrl }>
								{ __( 'Open in Code Editor', 'alkamy-code-and-file-manager' ) }
							</Button>
						) }
					</div>
				</Modal>
			) }

			{ trashTarget && (
				<Modal
					title={ __( 'Move snippet to Trash?', 'alkamy-code-and-file-manager' ) }
					onRequestClose={ () => ! isTrashing && setTrashTarget( null ) }
				>
					<p>
						{ sprintf(
							/* translators: %s: snippet title */
							__(
								'"%s" will stop running immediately and move to Trash.',
								'alkamy-code-and-file-manager'
							),
							trashTarget.title
						) }
					</p>
					<div className="alkamy-cfm-modal__footer">
						<Button
							variant="tertiary"
							onClick={ () => setTrashTarget( null ) }
							disabled={ isTrashing }
						>
							{ __( 'Cancel', 'alkamy-code-and-file-manager' ) }
						</Button>
						<Button
							variant="primary"
							isDestructive
							isBusy={ isTrashing }
							disabled={ isTrashing }
							onClick={ () => void handleConfirmTrash() }
						>
							{ __( 'Move to Trash', 'alkamy-code-and-file-manager' ) }
						</Button>
					</div>
				</Modal>
			) }
		</div>
	);
}
