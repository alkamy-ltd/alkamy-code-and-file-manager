import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';
import { Page } from '@wordpress/admin-ui';
import {
	Button,
	CheckboxControl,
	Notice,
	Spinner,
	TextareaControl,
} from '@wordpress/components';
import { PluginFooter } from './PluginFooter';
import { ScreenTabs } from './ScreenTabs';
import type { BootPayload, StatusPayload } from '../types';

export function ToolsScreen( { boot }: { boot: BootPayload } ) {
	const [ status, setStatus ] = useState< StatusPayload | null >( null );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState< string | null >( null );
	const [ notice, setNotice ] = useState< string | null >( null );

	const [ isRebuilding, setIsRebuilding ] = useState( false );
	const [ isExporting, setIsExporting ] = useState( false );
	const [ importJson, setImportJson ] = useState( '' );
	const [ skipDuplicates, setSkipDuplicates ] = useState( true );
	const [ isImporting, setIsImporting ] = useState( false );
	const [ copiedSafeUrl, setCopiedSafeUrl ] = useState( false );
	const fileInputRef = useRef< HTMLInputElement | null >( null );

	const loadStatus = useCallback( async () => {
		setIsLoading( true );
		setError( null );
		try {
			const data = ( await apiFetch( {
				path: `${ boot.restBase }/status`,
			} ) ) as StatusPayload;
			setStatus( data );
		} catch ( err ) {
			setError(
				err instanceof Error
					? err.message
					: __( 'Could not load status.', 'alkamy-code-and-file-manager' )
			);
		} finally {
			setIsLoading( false );
		}
	}, [ boot.restBase ] );

	useEffect( () => {
		void loadStatus();
	}, [ loadStatus ] );

	const handleExportAll = async () => {
		setIsExporting( true );
		setError( null );
		try {
			const payload = await apiFetch( { path: `${ boot.restBase }/export` } );
			const blob = new Blob( [ JSON.stringify( payload, null, 2 ) ], {
				type: 'application/json',
			} );
			const url = URL.createObjectURL( blob );
			const a = document.createElement( 'a' );
			a.href = url;
			a.download = `alkamy-code-and-file-manager-export-${ new Date().toISOString().slice( 0, 10 ) }.json`;
			a.click();
			URL.revokeObjectURL( url );
			setNotice( __( 'Exported all snippets to JSON.', 'alkamy-code-and-file-manager' ) );
		} catch ( err ) {
			setError(
				err instanceof Error ? err.message : __( 'Export failed.', 'alkamy-code-and-file-manager' )
			);
		} finally {
			setIsExporting( false );
		}
	};

	const handleImport = async () => {
		let parsed: { snippets?: unknown[] };
		try {
			parsed = JSON.parse( importJson ) as { snippets?: unknown[] };
		} catch {
			setError( __( 'Invalid JSON. Paste a valid Code Manager or Code Snippets JSON export.', 'alkamy-code-and-file-manager' ) );
			return;
		}
		if ( ! Array.isArray( parsed.snippets ) || parsed.snippets.length === 0 ) {
			setError( __( 'JSON must contain a non-empty "snippets" array.', 'alkamy-code-and-file-manager' ) );
			return;
		}

		setIsImporting( true );
		setError( null );
		setNotice( null );
		try {
			const res = ( await apiFetch( {
				path: `${ boot.restBase }/import`,
				method: 'POST',
				data: {
					snippets: parsed.snippets,
					skipDuplicates,
				},
			} ) ) as { importedCount: number; skippedCount: number };
			setNotice(
				sprintf(
					/* translators: 1: imported count, 2: skipped count */
					__( 'Imported %1$d snippet(s) (disabled by default). Skipped %2$d.', 'alkamy-code-and-file-manager' ),
					res.importedCount,
					res.skippedCount
				)
			);
			setImportJson( '' );
			void loadStatus();
		} catch ( err ) {
			setError(
				err instanceof Error ? err.message : __( 'Import failed.', 'alkamy-code-and-file-manager' )
			);
		} finally {
			setIsImporting( false );
		}
	};

	const handleRebuildFiles = async () => {
		setIsRebuilding( true );
		setError( null );
		setNotice( null );
		try {
			const res = ( await apiFetch( {
				path: `${ boot.restBase }/rebuild-files`,
				method: 'POST',
			} ) ) as { rebuilt: number; failed: number };
			setNotice(
				sprintf(
					/* translators: 1: rebuilt count, 2: failed count */
					__( 'Rebuilt %1$d snippet file(s) on disk (%2$d failed).', 'alkamy-code-and-file-manager' ),
					res.rebuilt,
					res.failed
				)
			);
			void loadStatus();
		} catch ( err ) {
			setError(
				err instanceof Error ? err.message : __( 'Could not rebuild files.', 'alkamy-code-and-file-manager' )
			);
		} finally {
			setIsRebuilding( false );
		}
	};

	const handleClearError = async ( id: string ) => {
		try {
			await apiFetch( {
				path: `${ boot.restBase }/scripts/${ id }/clear-error`,
				method: 'POST',
			} );
			setNotice( __( 'Cleared circuit breaker error.', 'alkamy-code-and-file-manager' ) );
			void loadStatus();
		} catch ( err ) {
			setError(
				err instanceof Error ? err.message : __( 'Could not clear error.', 'alkamy-code-and-file-manager' )
			);
		}
	};

	const handleFilePick = ( e: React.ChangeEvent< HTMLInputElement > ) => {
		const file = e.target.files?.[ 0 ];
		if ( ! file ) {
			return;
		}
		const reader = new FileReader();
		reader.onload = () => {
			setImportJson( String( reader.result || '' ) );
		};
		reader.readAsText( file );
		e.target.value = '';
	};

	return (
		<div className="alkamy-cfm-shell">
			<Page
				title={ __( 'Tools & Safety', 'alkamy-code-and-file-manager' ) }
				subTitle={ __(
					'Safe Mode recovery, PHP fatal-error circuit breaker, materialised files, and portable JSON import/export.',
					'alkamy-code-and-file-manager'
				) }
				actions={
					<div className="alkamy-cfm-header-actions">
						<Button
							variant="primary"
							size="compact"
							onClick={ () => void handleExportAll() }
							isBusy={ isExporting }
							disabled={ isExporting }
						>
							{ __( 'Export JSON', 'alkamy-code-and-file-manager' ) }
						</Button>
					</div>
				}
			>
				<ScreenTabs boot={ boot } active="tools" />

				{ ( error || notice ) && (
					<div className="alkamy-cfm-stack-notices">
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

				{ isLoading || ! status ? (
					<div className="alkamy-cfm-loading">
						<Spinner />
					</div>
				) : (
					<div className="alkamy-cfm-tools">
						<section className="alkamy-cfm-tools__section">
							<h2 className="alkamy-cfm-section-heading">
								{ __( 'Overview', 'alkamy-code-and-file-manager' ) }
							</h2>
							<div className="alkamy-cfm-stats-grid">
								<div className="alkamy-cfm-stat">
									<div className="alkamy-cfm-stat__label">{ __( 'Total Snippets', 'alkamy-code-and-file-manager' ) }</div>
									<div className="alkamy-cfm-stat__value">{ status.totalSnippets }</div>
								</div>
								<div className="alkamy-cfm-stat">
									<div className="alkamy-cfm-stat__label">{ __( 'Active', 'alkamy-code-and-file-manager' ) }</div>
									<div className="alkamy-cfm-stat__value">{ status.activeSnippets }</div>
								</div>
								<div className="alkamy-cfm-stat">
									<div className="alkamy-cfm-stat__label">{ __( 'Locked', 'alkamy-code-and-file-manager' ) }</div>
									<div className="alkamy-cfm-stat__value">{ status.lockedSnippets }</div>
								</div>
								<div className="alkamy-cfm-stat">
									<div className="alkamy-cfm-stat__label">{ __( 'By Language', 'alkamy-code-and-file-manager' ) }</div>
									<div className="alkamy-cfm-stat__sub">
										{ `HTML ${ status.byLanguage.html } · CSS ${ status.byLanguage.css } · JS ${ status.byLanguage.js } · PHP ${ status.byLanguage.php }` }
									</div>
								</div>
							</div>
						</section>

						<section className="alkamy-cfm-tools__section">
							<h2 className="alkamy-cfm-section-heading">
								{ __( 'PHP Circuit Breaker & Safe Mode', 'alkamy-code-and-file-manager' ) }
							</h2>
							<p className="alkamy-cfm-muted">
								{ __(
									'If a PHP snippet throws an exception or fatal error, Code Manager automatically disables it and logs the exact line. For manual recovery, open the Safe Mode URL below or add define( \'ALKAMY_CODE_MANAGER_SAFE_MODE\', true ); to wp-config.php.',
									'alkamy-code-and-file-manager'
								) }
							</p>

							<div className="alkamy-cfm-kv-row">
								<span className="alkamy-cfm-kv-row__label">
									{ __( 'Emergency Safe Mode URL', 'alkamy-code-and-file-manager' ) }
								</span>
								<div className="alkamy-cfm-kv-row__value">
									<code>{ status.safeModeUrl }</code>
									<Button
										size="compact"
										variant="secondary"
										onClick={ async () => {
											try {
												await navigator.clipboard.writeText( status.safeModeUrl );
												setCopiedSafeUrl( true );
												window.setTimeout( () => setCopiedSafeUrl( false ), 1600 );
											} catch {
												// Ignore clipboard error.
											}
										} }
									>
										{ copiedSafeUrl
											? __( 'Copied', 'alkamy-code-and-file-manager' )
											: __( 'Copy URL', 'alkamy-code-and-file-manager' ) }
									</Button>
								</div>
							</div>

							<div className="alkamy-cfm-kv-row">
								<span className="alkamy-cfm-kv-row__label">
									{ __( 'Materialised Snippets Directory', 'alkamy-code-and-file-manager' ) }
								</span>
								<div className="alkamy-cfm-kv-row__value">
									<code>{ status.snippetsDir }</code>
									<span
										className={ `alkamy-cfm-badge ${
											status.snippetsDirWritable
												? 'alkamy-cfm-badge--active'
												: 'alkamy-cfm-badge--error'
										}` }
									>
										{ status.snippetsDirWritable
											? __( 'Writable', 'alkamy-code-and-file-manager' )
											: __( 'Not writable', 'alkamy-code-and-file-manager' ) }
									</span>
									{ boot.canWrite && (
										<Button
											size="compact"
											variant="secondary"
											isBusy={ isRebuilding }
											disabled={ isRebuilding }
											onClick={ () => void handleRebuildFiles() }
										>
											{ __( 'Rebuild snippet files', 'alkamy-code-and-file-manager' ) }
										</Button>
									) }
								</div>
							</div>

							{ status.errors.length === 0 ? (
								<p className="alkamy-cfm-ok-line">
									{ __( 'No tripped PHP snippets recorded.', 'alkamy-code-and-file-manager' ) }
								</p>
							) : (
								<table className="alkamy-cfm-file-table">
									<thead>
										<tr>
											<th>{ __( 'Snippet', 'alkamy-code-and-file-manager' ) }</th>
											<th>{ __( 'Error', 'alkamy-code-and-file-manager' ) }</th>
											<th>{ __( 'Time', 'alkamy-code-and-file-manager' ) }</th>
											<th className="is-actions" />
										</tr>
									</thead>
									<tbody>
										{ status.errors.map( ( err ) => (
											<tr key={ err.id }>
												<td>
													<a
														href={ `${ boot.urls.editor }&id=${ err.id }` }
														className="alkamy-cfm-title-link"
													>
														{ err.title }
													</a>
												</td>
												<td>
													<code>
														{ err.message }
														{ err.line ? ` (line ${ err.line })` : '' }
													</code>
												</td>
												<td>{ err.time ? new Date( err.time ).toLocaleString() : '—' }</td>
												<td className="is-actions">
													{ boot.canWrite && err.id && (
														<Button
															size="small"
															variant="secondary"
															onClick={ () => void handleClearError( err.id! ) }
														>
															{ __( 'Clear', 'alkamy-code-and-file-manager' ) }
														</Button>
													) }
												</td>
											</tr>
										) ) }
									</tbody>
								</table>
							) }
						</section>

						{ boot.canWrite && (
							<section className="alkamy-cfm-tools__section">
								<h2 className="alkamy-cfm-section-heading">
									{ __( 'Import Snippets (JSON)', 'alkamy-code-and-file-manager' ) }
								</h2>
								<p className="alkamy-cfm-muted">
									{ __(
										'Supports both Alkamy Code and File Manager and Code Snippets JSON export files. Imported snippets are always created disabled so you can review them first.',
										'alkamy-code-and-file-manager'
									) }
								</p>

								<input
									ref={ fileInputRef }
									type="file"
									accept=".json,application/json"
									style={ { display: 'none' } }
									onChange={ handleFilePick }
								/>

								<div className="alkamy-cfm-import-actions">
									<Button
										size="compact"
										variant="secondary"
										onClick={ () => fileInputRef.current?.click() }
									>
										{ __( 'Choose JSON file', 'alkamy-code-and-file-manager' ) }
									</Button>
									<CheckboxControl
										label={ __( 'Skip snippets with matching names', 'alkamy-code-and-file-manager' ) }
										checked={ skipDuplicates }
										onChange={ setSkipDuplicates }
										__nextHasNoMarginBottom
									/>
								</div>

								<TextareaControl
									label={ __( 'JSON payload', 'alkamy-code-and-file-manager' ) }
									value={ importJson }
									onChange={ setImportJson }
									rows={ 8 }
									placeholder='{"format": "alkamy-code-and-file-manager", "snippets": [...]}'
									className="alkamy-cfm-modal__code"
									__nextHasNoMarginBottom
								/>

								<div className="alkamy-cfm-import-submit">
									<Button
										variant="primary"
										size="compact"
										isBusy={ isImporting }
										disabled={ isImporting || ! importJson.trim() }
										onClick={ () => void handleImport() }
									>
										{ __( 'Import snippets', 'alkamy-code-and-file-manager' ) }
									</Button>
								</div>
							</section>
						) }
					</div>
				) }
			</Page>

			<PluginFooter version={ boot.version } />
		</div>
	);
}
