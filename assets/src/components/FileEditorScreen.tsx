import { useCallback, useEffect, useMemo, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';
import { Page } from '@wordpress/admin-ui';
import {
	Button,
	CheckboxControl,
	CustomSelectControl,
	DropdownMenu,
	MenuGroup,
	MenuItem,
	Modal,
	Notice,
	SearchControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { moreVertical } from '@wordpress/icons';
import { PluginFooter } from './PluginFooter';
import { ScreenTabs } from './ScreenTabs';
import { CodeMirrorEditor, languageFromExtension } from './CodeMirrorEditor';
import type { BootPayload, FileEntry, FileReadResult, FileRoot } from '../types';

function fmtSize( bytes: number ): string {
	if ( ! bytes ) {
		return '0 B';
	}
	const units = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
	const i = Math.min( units.length - 1, Math.floor( Math.log( bytes ) / Math.log( 1024 ) ) );
	const n = bytes / Math.pow( 1024, i );
	return `${ i === 0 ? n : n.toFixed( 1 ) } ${ units[ i ] }`;
}

function fmtMtime( mtime: number ): string {
	if ( ! mtime ) {
		return '';
	}
	try {
		return new Date( mtime * 1000 ).toLocaleString();
	} catch {
		return '';
	}
}

function joinPath( dir: string, name: string ): string {
	return dir ? `${ dir }/${ name }` : name;
}

function parentOf( path: string ): string {
	const i = path.lastIndexOf( '/' );
	return i < 0 ? '' : path.slice( 0, i );
}

function baseName( path: string ): string {
	return path.split( '/' ).pop() || path;
}

function entryFullPath( cwd: string, entry: FileEntry ): string {
	return joinPath( cwd, entry.path || entry.name );
}

function entryGlyph( entry: FileEntry ): string {
	if ( entry.type === 'dir' ) {
		return 'dashicons-category';
	}
	const ext = ( entry.ext || '' ).toLowerCase();
	if ( [ 'png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'bmp', 'ico' ].includes( ext ) ) {
		return 'dashicons-format-image';
	}
	if ( [ 'zip', 'tar', 'gz', 'tgz', 'rar', '7z' ].includes( ext ) ) {
		return 'dashicons-media-archive';
	}
	if ( [ 'php', 'js', 'ts', 'tsx', 'jsx', 'css', 'scss', 'html', 'json', 'xml', 'sql', 'sh' ].includes( ext ) ) {
		return 'dashicons-editor-code';
	}
	return 'dashicons-media-text';
}

function highlightMatch( text: string, query: string ): React.ReactNode {
	const needle = query.trim();
	if ( ! needle ) {
		return text;
	}
	const low = text.toLowerCase();
	const nlow = needle.toLowerCase();
	const parts: React.ReactNode[] = [];
	let i = 0;
	let idx = low.indexOf( nlow, i );
	while ( idx !== -1 ) {
		if ( idx > i ) {
			parts.push( text.slice( i, idx ) );
		}
		parts.push( <mark key={ idx }>{ text.slice( idx, idx + needle.length ) }</mark> );
		i = idx + needle.length;
		idx = low.indexOf( nlow, i );
	}
	parts.push( text.slice( i ) );
	return parts;
}

export function FileEditorScreen( { boot }: { boot: BootPayload } ) {
	const [ roots, setRoots ] = useState< FileRoot[] >( [] );
	const [ rootId, setRootId ] = useState< string >( '' );
	const [ loadingRoots, setLoadingRoots ] = useState( true );

	const [ cwd, setCwd ] = useState( '' );
	const [ query, setQuery ] = useState( '' );
	const [ searchContents, setSearchContents ] = useState( false );
	const [ viewMode, setViewMode ] = useState< 'list' | 'grid' >( 'list' );

	const [ entries, setEntries ] = useState< FileEntry[] >( [] );
	const [ truncated, setTruncated ] = useState( false );
	const [ loadingList, setLoadingList ] = useState( false );
	const [ reloadKey, setReloadKey ] = useState( 0 );

	const [ selectedFile, setSelectedFile ] = useState< string | null >( null );
	const [ fileData, setFileData ] = useState< FileReadResult | null >( null );
	const [ loadingFile, setLoadingFile ] = useState( false );
	const [ editedContent, setEditedContent ] = useState( '' );
	const [ fileDirty, setFileDirty ] = useState( false );
	const [ savingFile, setSavingFile ] = useState( false );
	const [ editorMaximized, setEditorMaximized ] = useState( false );
	const [ confirmSensitiveOpen, setConfirmSensitiveOpen ] = useState( false );

	const [ error, setError ] = useState< string | null >( null );
	const [ notice, setNotice ] = useState< string | null >( null );

	// Modals
	const [ showRootsModal, setShowRootsModal ] = useState( false );
	const [ rootsDraft, setRootsDraft ] = useState< Array< { label: string; path: string } > >( [] );
	const [ savingRoots, setSavingRoots ] = useState( false );

	const [ createModal, setCreateModal ] = useState< 'file' | 'dir' | null >( null );
	const [ createName, setCreateName ] = useState( '' );

	const [ renameTarget, setRenameTarget ] = useState< FileEntry | null >( null );
	const [ renameValue, setRenameValue ] = useState( '' );

	const [ chmodTarget, setChmodTarget ] = useState< FileEntry | null >( null );
	const [ chmodValue, setChmodValue ] = useState( '644' );

	const [ deleteTarget, setDeleteTarget ] = useState< FileEntry | null >( null );
	const [ isBusyModal, setIsBusyModal ] = useState( false );

	const uploadInputRef = useRef< HTMLInputElement | null >( null );

	const downloadUrl = useCallback(
		( r: string, path: string ) => {
			const restBaseFull = `${ boot.restRoot.replace( /\/$/, '' ) }${ boot.restBase }`;
			return `${ restBaseFull }/files/download?root=${ encodeURIComponent(
				r
			) }&path=${ encodeURIComponent( path ) }&_wpnonce=${ encodeURIComponent(
				boot.nonce
			) }`;
		},
		[ boot.nonce, boot.restBase, boot.restRoot ]
	);

	const loadRoots = useCallback( async () => {
		if ( ! boot.canWrite ) {
			setLoadingRoots( false );
			return;
		}
		setLoadingRoots( true );
		setError( null );
		try {
			const res = ( await apiFetch( {
				path: `${ boot.restBase }/files/roots`,
			} ) ) as { roots: FileRoot[] };
			const list = Array.isArray( res.roots ) ? res.roots : [];
			setRoots( list );
			setRootId( ( cur ) =>
				cur && list.some( ( r ) => r.id === cur ) ? cur : list[ 0 ]?.id || ''
			);
		} catch ( err ) {
			setError(
				err instanceof Error
					? err.message
					: __( 'Could not load filesystem roots.', 'alkamy-code-and-file-manager' )
			);
		} finally {
			setLoadingRoots( false );
		}
	}, [ boot.canWrite, boot.restBase ] );

	useEffect( () => {
		void loadRoots();
	}, [ loadRoots ] );

	const activeRoot = useMemo(
		() => roots.find( ( r ) => r.id === rootId ) ?? null,
		[ rootId, roots ]
	);

	const refreshList = useCallback( () => {
		setReloadKey( ( k ) => k + 1 );
	}, [] );

	useEffect( () => {
		if ( ! rootId || ! boot.canWrite ) {
			return;
		}
		let cancelled = false;
		setLoadingList( true );
		setError( null );
		const q = query.trim();
		const endpoint = q
			? `${ boot.restBase }/files/search?root=${ encodeURIComponent(
					rootId
			  ) }&path=${ encodeURIComponent( cwd ) }&q=${ encodeURIComponent( q ) }${
					searchContents ? '&content=1' : ''
			  }`
			: `${ boot.restBase }/files/list?root=${ encodeURIComponent(
					rootId
			  ) }&path=${ encodeURIComponent( cwd ) }`;

		apiFetch( { path: endpoint } )
			.then( ( res ) => {
				if ( cancelled ) {
					return;
				}
				const data = res as {
					entries?: FileEntry[];
					results?: FileEntry[];
					truncated?: boolean;
					capped?: boolean;
				};
				setEntries( q ? data.results || [] : data.entries || [] );
				setTruncated( Boolean( q ? data.capped : data.truncated ) );
			} )
			.catch( ( err ) => {
				if ( ! cancelled ) {
					setError(
						err instanceof Error
							? err.message
							: __( 'Could not read directory.', 'alkamy-code-and-file-manager' )
					);
					setEntries( [] );
				}
			} )
			.finally( () => {
				if ( ! cancelled ) {
					setLoadingList( false );
				}
			} );

		return () => {
			cancelled = true;
		};
	}, [ boot.canWrite, boot.restBase, cwd, query, reloadKey, rootId, searchContents ] );

	useEffect( () => {
		if ( ! rootId || ! selectedFile || ! boot.canWrite ) {
			setFileData( null );
			setEditedContent( '' );
			setFileDirty( false );
			return;
		}
		let cancelled = false;
		setLoadingFile( true );
		setFileData( null );
		setFileDirty( false );
		apiFetch( {
			path: `${ boot.restBase }/files/read?root=${ encodeURIComponent(
				rootId
			) }&path=${ encodeURIComponent( selectedFile ) }`,
		} )
			.then( ( res ) => {
				if ( ! cancelled ) {
					const data = res as FileReadResult;
					setFileData( data );
					setEditedContent( data.content || '' );
				}
			} )
			.catch( ( err ) => {
				if ( ! cancelled ) {
					setError(
						err instanceof Error
							? err.message
							: __( 'Could not read file.', 'alkamy-code-and-file-manager' )
					);
				}
			} )
			.finally( () => {
				if ( ! cancelled ) {
					setLoadingFile( false );
				}
			} );

		return () => {
			cancelled = true;
		};
	}, [ boot.canWrite, boot.restBase, rootId, selectedFile ] );

	const handleSaveFile = useCallback(
		async ( confirmSensitive = false ) => {
			if ( ! rootId || ! selectedFile || ! fileData ) {
				return;
			}
			if ( fileData.sensitive && ! confirmSensitive ) {
				setConfirmSensitiveOpen( true );
				return;
			}
			setSavingFile( true );
			setError( null );
			setNotice( null );
			try {
				const res = ( await apiFetch( {
					path: `${ boot.restBase }/files/write`,
					method: 'POST',
					data: {
						root: rootId,
						path: selectedFile,
						content: editedContent,
						confirm_sensitive: confirmSensitive,
					},
				} ) ) as { bytes: number; mtime: number };
				setFileDirty( false );
				setFileData( ( prev ) =>
					prev ? { ...prev, size: res.bytes, mtime: res.mtime } : prev
				);
				setNotice(
					sprintf(
						/* translators: 1: filename, 2: size */
						__( 'Saved "%1$s" (%2$s).', 'alkamy-code-and-file-manager' ),
						fileData.name,
						fmtSize( res.bytes )
					)
				);
				setConfirmSensitiveOpen( false );
				refreshList();
			} catch ( err ) {
				setError(
					err instanceof Error
						? err.message
						: __( 'Could not save file.', 'alkamy-code-and-file-manager' )
				);
			} finally {
				setSavingFile( false );
			}
		},
		[ boot.restBase, editedContent, fileData, refreshList, rootId, selectedFile ]
	);

	const handleCreateEntry = async () => {
		if ( ! createModal || ! createName.trim() ) {
			return;
		}
		setIsBusyModal( true );
		setError( null );
		const targetPath = joinPath( cwd, createName.trim() );
		try {
			await apiFetch( {
				path: `${ boot.restBase }/files/create`,
				method: 'POST',
				data: { root: rootId, path: targetPath, type: createModal },
			} );
			setNotice(
				createModal === 'dir'
					? __( 'Folder created.', 'alkamy-code-and-file-manager' )
					: __( 'File created.', 'alkamy-code-and-file-manager' )
			);
			if ( createModal === 'file' ) {
				setSelectedFile( targetPath );
			}
			setCreateModal( null );
			setCreateName( '' );
			refreshList();
		} catch ( err ) {
			setError(
				err instanceof Error ? err.message : __( 'Could not create entry.', 'alkamy-code-and-file-manager' )
			);
		} finally {
			setIsBusyModal( false );
		}
	};

	const handleRename = async () => {
		if ( ! renameTarget || ! renameValue.trim() ) {
			return;
		}
		const from = entryFullPath( cwd, renameTarget );
		const to = joinPath( parentOf( from ), renameValue.trim() );
		if ( from === to ) {
			setRenameTarget( null );
			return;
		}
		setIsBusyModal( true );
		setError( null );
		try {
			await apiFetch( {
				path: `${ boot.restBase }/files/move`,
				method: 'POST',
				data: { root: rootId, from, to },
			} );
			if ( selectedFile === from ) {
				setSelectedFile( to );
			}
			setRenameTarget( null );
			setNotice( __( 'Renamed successfully.', 'alkamy-code-and-file-manager' ) );
			refreshList();
		} catch ( err ) {
			setError(
				err instanceof Error ? err.message : __( 'Could not rename entry.', 'alkamy-code-and-file-manager' )
			);
		} finally {
			setIsBusyModal( false );
		}
	};

	const handleDuplicate = async ( entry: FileEntry ) => {
		const from = entryFullPath( cwd, entry );
		const dot = entry.name.lastIndexOf( '.' );
		const copyName =
			entry.type === 'file' && dot > 0
				? `${ entry.name.slice( 0, dot ) }-copy${ entry.name.slice( dot ) }`
				: `${ entry.name }-copy`;
		const to = joinPath( parentOf( from ), copyName );
		setError( null );
		try {
			await apiFetch( {
				path: `${ boot.restBase }/files/copy`,
				method: 'POST',
				data: { root: rootId, from, to },
			} );
			setNotice( __( 'Entry duplicated.', 'alkamy-code-and-file-manager' ) );
			refreshList();
		} catch ( err ) {
			setError(
				err instanceof Error ? err.message : __( 'Could not duplicate entry.', 'alkamy-code-and-file-manager' )
			);
		}
	};

	const handleChmod = async () => {
		if ( ! chmodTarget || ! chmodValue.trim() ) {
			return;
		}
		setIsBusyModal( true );
		setError( null );
		try {
			await apiFetch( {
				path: `${ boot.restBase }/files/chmod`,
				method: 'POST',
				data: {
					root: rootId,
					path: entryFullPath( cwd, chmodTarget ),
					mode: chmodValue.trim(),
				},
			} );
			setChmodTarget( null );
			setNotice( __( 'Permissions updated.', 'alkamy-code-and-file-manager' ) );
			refreshList();
		} catch ( err ) {
			setError(
				err instanceof Error ? err.message : __( 'Could not update permissions.', 'alkamy-code-and-file-manager' )
			);
		} finally {
			setIsBusyModal( false );
		}
	};

	const handleCompress = async ( entry: FileEntry ) => {
		const full = entryFullPath( cwd, entry );
		const dest = joinPath( parentOf( full ), `${ entry.name }.zip` );
		setError( null );
		try {
			await apiFetch( {
				path: `${ boot.restBase }/files/archive`,
				method: 'POST',
				data: { root: rootId, paths: [ full ], dest },
			} );
			setNotice( __( 'ZIP archive created.', 'alkamy-code-and-file-manager' ) );
			refreshList();
		} catch ( err ) {
			setError(
				err instanceof Error ? err.message : __( 'Could not create archive.', 'alkamy-code-and-file-manager' )
			);
		}
	};

	const handleExtract = async ( entry: FileEntry ) => {
		const full = entryFullPath( cwd, entry );
		setError( null );
		try {
			await apiFetch( {
				path: `${ boot.restBase }/files/extract`,
				method: 'POST',
				data: { root: rootId, path: full },
			} );
			setNotice( __( 'Archive extracted.', 'alkamy-code-and-file-manager' ) );
			refreshList();
		} catch ( err ) {
			setError(
				err instanceof Error ? err.message : __( 'Could not extract archive.', 'alkamy-code-and-file-manager' )
			);
		}
	};

	const handleConfirmDelete = async () => {
		if ( ! deleteTarget ) {
			return;
		}
		const full = entryFullPath( cwd, deleteTarget );
		setIsBusyModal( true );
		setError( null );
		try {
			await apiFetch( {
				path: `${ boot.restBase }/files/delete`,
				method: 'POST',
				data: { root: rootId, path: full },
			} );
			if ( selectedFile === full ) {
				setSelectedFile( null );
			}
			setDeleteTarget( null );
			setNotice( __( 'Deleted permanently.', 'alkamy-code-and-file-manager' ) );
			refreshList();
		} catch ( err ) {
			setError(
				err instanceof Error ? err.message : __( 'Could not delete entry.', 'alkamy-code-and-file-manager' )
			);
		} finally {
			setIsBusyModal( false );
		}
	};

	const handleUploadFiles = async ( files: FileList | null ) => {
		const list = Array.from( files || [] );
		if ( ! list.length || ! rootId ) {
			return;
		}
		setError( null );
		let ok = 0;
		let fail = 0;
		const restBaseFull = `${ boot.restRoot.replace( /\/$/, '' ) }${ boot.restBase }`;

		for ( const file of list ) {
			try {
				const fd = new FormData();
				fd.append( 'file', file );
				const resp = await window.fetch(
					`${ restBaseFull }/files/upload?root=${ encodeURIComponent(
						rootId
					) }&path=${ encodeURIComponent( cwd ) }`,
					{
						method: 'POST',
						headers: {
							'X-WP-Nonce': boot.nonce,
							Accept: 'application/json',
						},
						credentials: 'include',
						body: fd,
					}
				);
				if ( ! resp.ok ) {
					throw new Error( `HTTP ${ resp.status }` );
				}
				ok++;
			} catch {
				fail++;
			}
		}

		if ( fail > 0 ) {
			setError(
				sprintf(
					/* translators: 1: uploaded count, 2: total count, 3: failed count */
					__( 'Uploaded %1$d/%2$d files (%3$d failed).', 'alkamy-code-and-file-manager' ),
					ok,
					list.length,
					fail
				)
			);
		} else {
			setNotice(
				sprintf(
					/* translators: %d: uploaded file count */
					__( 'Uploaded %d file(s).', 'alkamy-code-and-file-manager' ),
					ok
				)
			);
		}
		refreshList();
	};

	const handleSaveRoots = async () => {
		setSavingRoots( true );
		setError( null );
		try {
			const payload = rootsDraft
				.filter( ( r ) => r.path.trim() )
				.map( ( r ) => ( { label: r.label.trim(), path: r.path.trim() } ) );
			const res = ( await apiFetch( {
				path: `${ boot.restBase }/files/roots`,
				method: 'POST',
				data: { roots: payload },
			} ) ) as { roots: FileRoot[] };
			setRoots( res.roots || [] );
			if ( ! ( res.roots || [] ).some( ( r ) => r.id === rootId ) ) {
				setRootId( res.roots?.[ 0 ]?.id || '' );
				setCwd( '' );
				setSelectedFile( null );
			}
			setShowRootsModal( false );
			setNotice( __( 'Filesystem roots saved.', 'alkamy-code-and-file-manager' ) );
		} catch ( err ) {
			setError(
				err instanceof Error ? err.message : __( 'Could not save roots.', 'alkamy-code-and-file-manager' )
			);
		} finally {
			setSavingRoots( false );
		}
	};

	const rootOptions = useMemo(
		() =>
			roots.map( ( r ) => ( {
				key: r.id,
				name: `${ r.label }${ r.exists ? '' : ' (missing)' }`,
			} ) ),
		[ roots ]
	);

	const selectedRootOption =
		rootOptions.find( ( o ) => o.key === rootId ) ?? rootOptions[ 0 ];

	const breadcrumbParts = cwd ? cwd.split( '/' ) : [];

	const isImage = Boolean( fileData?.mime?.startsWith( 'image/' ) );
	const isTextEditable = Boolean(
		fileData && ! fileData.binary && ! fileData.too_large && ! isImage
	);

	const renderRowMenu = ( entry: FileEntry ) => {
		const full = entryFullPath( cwd, entry );
		return (
			<DropdownMenu
				icon={ moreVertical }
				label={ sprintf(
					/* translators: %s: file or folder name */
					__( 'Actions for %s', 'alkamy-code-and-file-manager' ),
					entry.name
				) }
				toggleProps={ { size: 'small' } }
			>
				{ ( { onClose } ) => (
					<>
						<MenuGroup>
							<MenuItem
								onClick={ () => {
									onClose();
									if ( entry.type === 'dir' ) {
										setCwd( full );
										setSelectedFile( null );
										setQuery( '' );
									} else {
										setSelectedFile( full );
									}
								} }
							>
								{ __( 'Open', 'alkamy-code-and-file-manager' ) }
							</MenuItem>
							{ entry.type === 'file' && (
								<MenuItem
									onClick={ () => {
										onClose();
										window.open( downloadUrl( rootId, full ), '_blank' );
									} }
								>
									{ __( 'Download', 'alkamy-code-and-file-manager' ) }
								</MenuItem>
							) }
						</MenuGroup>
						<MenuGroup>
							<MenuItem
								onClick={ () => {
									onClose();
									setRenameTarget( entry );
									setRenameValue( entry.name );
								} }
							>
								{ __( 'Rename', 'alkamy-code-and-file-manager' ) }
							</MenuItem>
							<MenuItem
								onClick={ () => {
									onClose();
									void handleDuplicate( entry );
								} }
							>
								{ __( 'Duplicate', 'alkamy-code-and-file-manager' ) }
							</MenuItem>
							<MenuItem
								onClick={ () => {
									onClose();
									setChmodTarget( entry );
									setChmodValue( '644' );
								} }
							>
								{ __( 'Permissions (chmod)', 'alkamy-code-and-file-manager' ) }
							</MenuItem>
							<MenuItem
								onClick={ () => {
									onClose();
									void handleCompress( entry );
								} }
							>
								{ __( 'Compress to .zip', 'alkamy-code-and-file-manager' ) }
							</MenuItem>
							{ entry.ext === 'zip' && (
								<MenuItem
									onClick={ () => {
										onClose();
										void handleExtract( entry );
									} }
								>
									{ __( 'Extract here', 'alkamy-code-and-file-manager' ) }
								</MenuItem>
							) }
						</MenuGroup>
						<MenuGroup>
							<MenuItem
								isDestructive
								onClick={ () => {
									onClose();
									setDeleteTarget( entry );
								} }
							>
								{ __( 'Delete', 'alkamy-code-and-file-manager' ) }
							</MenuItem>
						</MenuGroup>
					</>
				) }
			</DropdownMenu>
		);
	};

	return (
		<div className="alkamy-cfm-shell">
			<Page
				title={ __( 'File Editor', 'alkamy-code-and-file-manager' ) }
				subTitle={ __(
					'Browse and edit files on disk inside admin-configured jailed roots with PHP syntax protection.',
					'alkamy-code-and-file-manager'
				) }
				badges={
					activeRoot ? (
						<span
							className={ `alkamy-cfm-badge ${
								activeRoot.exists ? 'alkamy-cfm-badge--active' : 'alkamy-cfm-badge--error'
							}` }
						>
							{ activeRoot.label }
						</span>
					) : undefined
				}
				actions={
					<div className="alkamy-cfm-header-actions">
						{ boot.canWrite && (
							<Button
								variant="primary"
								size="compact"
								onClick={ () => uploadInputRef.current?.click() }
								disabled={ ! activeRoot?.exists }
							>
								{ __( 'Upload Files', 'alkamy-code-and-file-manager' ) }
							</Button>
						) }
						<DropdownMenu
							icon={ moreVertical }
							label={ __( 'File editor options', 'alkamy-code-and-file-manager' ) }
							toggleProps={ { size: 'compact' } }
						>
							{ ( { onClose } ) => (
								<>
									{ boot.canWrite && (
										<MenuGroup label={ __( 'Create', 'alkamy-code-and-file-manager' ) }>
											<MenuItem
												onClick={ () => {
													onClose();
													setCreateName( '' );
													setCreateModal( 'file' );
												} }
											>
												{ __( 'New file', 'alkamy-code-and-file-manager' ) }
											</MenuItem>
											<MenuItem
												onClick={ () => {
													onClose();
													setCreateName( '' );
													setCreateModal( 'dir' );
												} }
											>
												{ __( 'New folder', 'alkamy-code-and-file-manager' ) }
											</MenuItem>
										</MenuGroup>
									) }
									<MenuGroup label={ __( 'Configuration', 'alkamy-code-and-file-manager' ) }>
										{ boot.canWrite && (
											<MenuItem
												onClick={ () => {
													onClose();
													setRootsDraft(
														roots.map( ( r ) => ( { label: r.label, path: r.path } ) )
													);
													setShowRootsModal( true );
												} }
											>
												{ __( 'Manage jailed roots', 'alkamy-code-and-file-manager' ) }
											</MenuItem>
										) }
										<MenuItem
											onClick={ () => {
												onClose();
												refreshList();
											} }
										>
											{ __( 'Refresh directory', 'alkamy-code-and-file-manager' ) }
										</MenuItem>
									</MenuGroup>
								</>
							) }
						</DropdownMenu>
					</div>
				}
			>
				<ScreenTabs boot={ boot } active="files" />

				<input
					ref={ uploadInputRef }
					type="file"
					multiple
					style={ { display: 'none' } }
					onChange={ ( e ) => {
						void handleUploadFiles( e.target.files );
						e.target.value = '';
					} }
				/>

				{ ( error || notice || ! boot.canWrite ) && (
					<div className="alkamy-cfm-stack-notices">
						{ ! boot.canWrite && (
							<Notice status="warning" isDismissible={ false }>
								{ __(
									'File Editor requires both manage_options and unfiltered_html capabilities.',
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

				{ boot.canWrite && (
					<div className="alkamy-cfm-files">
						{ loadingRoots ? (
							<div className="alkamy-cfm-loading">
								<Spinner />
							</div>
						) : (
							<>
								<div className="alkamy-cfm-files__bar">
									<div className="alkamy-cfm-files__root-picker">
										{ rootOptions.length > 0 && (
											<CustomSelectControl
												__next40pxDefaultSize
												label={ __( 'Jailed root', 'alkamy-code-and-file-manager' ) }
												options={ rootOptions }
												value={ selectedRootOption }
												onChange={ ( { selectedItem } ) => {
													if ( selectedItem ) {
														setRootId( selectedItem.key );
														setCwd( '' );
														setSelectedFile( null );
														setQuery( '' );
													}
												} }
											/>
										) }
									</div>

									<div className="alkamy-cfm-files__search">
										<SearchControl
											label={ __( 'Search files', 'alkamy-code-and-file-manager' ) }
											value={ query }
											onChange={ setQuery }
											placeholder={
												cwd
													? sprintf(
															/* translators: %s: current folder name */
															__( 'Search inside %s…', 'alkamy-code-and-file-manager' ),
															baseName( cwd )
													  )
													: sprintf(
															/* translators: %s: root label */
															__( 'Search %s…', 'alkamy-code-and-file-manager' ),
															activeRoot?.label || 'files'
													  )
											}
											__nextHasNoMarginBottom
										/>
										{ query.trim() !== '' && (
											<CheckboxControl
												label={ __( 'Search inside file contents', 'alkamy-code-and-file-manager' ) }
												checked={ searchContents }
												onChange={ setSearchContents }
												__nextHasNoMarginBottom
											/>
										) }
									</div>

									<div className="alkamy-cfm-files__quick-actions">
										<Button
											size="compact"
											variant={ viewMode === 'list' ? 'primary' : 'secondary' }
											onClick={ () => setViewMode( 'list' ) }
										>
											{ __( 'List', 'alkamy-code-and-file-manager' ) }
										</Button>
										<Button
											size="compact"
											variant={ viewMode === 'grid' ? 'primary' : 'secondary' }
											onClick={ () => setViewMode( 'grid' ) }
										>
											{ __( 'Grid', 'alkamy-code-and-file-manager' ) }
										</Button>
										<Button
											size="compact"
											variant="secondary"
											onClick={ () => {
												setCreateName( '' );
												setCreateModal( 'file' );
											} }
										>
											{ __( 'New file', 'alkamy-code-and-file-manager' ) }
										</Button>
										<Button
											size="compact"
											variant="secondary"
											onClick={ () => {
												setCreateName( '' );
												setCreateModal( 'dir' );
											} }
										>
											{ __( 'New folder', 'alkamy-code-and-file-manager' ) }
										</Button>
									</div>
								</div>

								<div className="alkamy-cfm-files__crumbs">
									{ cwd && (
										<Button
											size="small"
											variant="secondary"
											onClick={ () => {
												setCwd( parentOf( cwd ) );
												setSelectedFile( null );
												setQuery( '' );
											} }
										>
											{ __( '↑ Up', 'alkamy-code-and-file-manager' ) }
										</Button>
									) }
									<button
										type="button"
										className="alkamy-cfm-crumb-btn"
										onClick={ () => {
											setCwd( '' );
											setSelectedFile( null );
											setQuery( '' );
										} }
									>
										{ activeRoot?.label || rootId }
									</button>
									{ breadcrumbParts.map( ( part, i ) => {
										const partPath = breadcrumbParts.slice( 0, i + 1 ).join( '/' );
										return (
											<span key={ partPath } className="alkamy-cfm-crumb-seg">
												<span className="alkamy-cfm-crumb-sep">/</span>
												<button
													type="button"
													className="alkamy-cfm-crumb-btn"
													onClick={ () => {
														setCwd( partPath );
														setSelectedFile( null );
														setQuery( '' );
													} }
												>
													{ part }
												</button>
											</span>
										);
									} ) }
									{ activeRoot && (
										<span className="alkamy-cfm-files__root-path">
											<code>{ activeRoot.path }</code>
										</span>
									) }
								</div>

								<div
									className={ `alkamy-cfm-files__split ${
										selectedFile ? 'has-preview' : ''
									} ${ editorMaximized ? 'is-maximized' : '' }` }
								>
									<div className="alkamy-cfm-files__list-pane">
										{ loadingList ? (
											<div className="alkamy-cfm-loading">
												<Spinner />
											</div>
										) : entries.length === 0 ? (
											<div className="alkamy-cfm-empty">
												{ query.trim()
													? sprintf(
															/* translators: %s: search query */
															__( 'No matches for "%s".', 'alkamy-code-and-file-manager' ),
															query.trim()
													  )
													: __( 'This directory is empty.', 'alkamy-code-and-file-manager' ) }
											</div>
										) : viewMode === 'grid' ? (
											<div className="alkamy-cfm-file-grid">
												{ entries.map( ( entry ) => {
													const full = entryFullPath( cwd, entry );
													const isSel = selectedFile === full;
													return (
														<div
															key={ entry.path || entry.name }
															className={ `alkamy-cfm-file-card ${
																isSel ? 'is-selected' : ''
															}` }
															onClick={ () => {
																if ( entry.type === 'dir' ) {
																	setCwd( full );
																	setSelectedFile( null );
																	setQuery( '' );
																} else {
																	setSelectedFile( full );
																}
															} }
														>
															<div className="alkamy-cfm-file-card__top">
																<span
																	className={ `dashicons ${ entryGlyph(
																		entry
																	) } alkamy-cfm-file-icon ${
																		entry.type === 'dir' ? 'is-dir' : ''
																	}` }
																	aria-hidden="true"
																/>
																<div
																	onClick={ ( ev ) => ev.stopPropagation() }
																>
																	{ renderRowMenu( entry ) }
																</div>
															</div>
															<div className="alkamy-cfm-file-card__name" title={ entry.name }>
																{ entry.name }
																{ entry.is_link ? ' ↗' : '' }
															</div>
															<div className="alkamy-cfm-file-card__meta">
																{ entry.type === 'dir'
																	? __( 'Folder', 'alkamy-code-and-file-manager' )
																	: fmtSize( entry.size ) }
															</div>
														</div>
													);
												} ) }
											</div>
										) : (
											<table className="alkamy-cfm-file-table">
												<thead>
													<tr>
														<th>{ __( 'Name', 'alkamy-code-and-file-manager' ) }</th>
														<th className="is-num">{ __( 'Size', 'alkamy-code-and-file-manager' ) }</th>
														<th>{ __( 'Modified', 'alkamy-code-and-file-manager' ) }</th>
														<th>{ __( 'Perms', 'alkamy-code-and-file-manager' ) }</th>
														<th className="is-actions" />
													</tr>
												</thead>
												<tbody>
													{ entries.map( ( entry ) => {
														const full = entryFullPath( cwd, entry );
														const isSel = entry.type === 'file' && selectedFile === full;
														const relDir =
															query.trim() && entry.path && parentOf( entry.path )
																? parentOf( entry.path )
																: '';
														return (
															<tr
																key={ entry.path || entry.name }
																className={ isSel ? 'is-selected' : '' }
																onClick={ () => {
																	if ( entry.type === 'dir' ) {
																		setCwd( full );
																		setSelectedFile( null );
																		setQuery( '' );
																	} else {
																		setSelectedFile( full );
																	}
																} }
															>
																<td>
																	<div className="alkamy-cfm-file-row-name">
																		<span
																			className={ `dashicons ${ entryGlyph(
																				entry
																			) } alkamy-cfm-file-icon ${
																				entry.type === 'dir' ? 'is-dir' : ''
																			}` }
																			aria-hidden="true"
																		/>
																		<span>{ entry.name }</span>
																		{ relDir && (
																			<span className="alkamy-cfm-muted">
																				— { relDir }
																			</span>
																		) }
																		{ entry.is_link && (
																			<span className="alkamy-cfm-muted">↗ link</span>
																		) }
																	</div>
																	{ entry.match === 'content' && entry.snippet && (
																		<div className="alkamy-cfm-file-snippet">
																			{ highlightMatch( entry.snippet, query ) }
																		</div>
																	) }
																</td>
																<td className="is-num">
																	{ entry.type === 'dir' ? '—' : fmtSize( entry.size ) }
																</td>
																<td>{ fmtMtime( entry.mtime ) }</td>
																<td>
																	<code>{ entry.perms }</code>
																</td>
																<td
																	className="is-actions"
																	onClick={ ( ev ) => ev.stopPropagation() }
																>
																	{ renderRowMenu( entry ) }
																</td>
															</tr>
														);
													} ) }
												</tbody>
											</table>
										) }
										{ truncated && (
											<div className="alkamy-cfm-files__truncated">
												{ __(
													'Listing truncated — refine your search or open a subfolder.',
													'alkamy-code-and-file-manager'
												) }
											</div>
										) }
									</div>

									{ selectedFile && (
										<div className="alkamy-cfm-files__editor-pane">
											<div className="alkamy-cfm-files__editor-head">
												<div className="alkamy-cfm-files__editor-title">
													<strong>
														{ baseName( selectedFile ) }
														{ fileDirty ? ' •' : '' }
													</strong>
													<span className="alkamy-cfm-muted">{ selectedFile }</span>
												</div>
												<div className="alkamy-cfm-files__editor-actions">
													{ isTextEditable && (
														<Button
															size="compact"
															variant="primary"
															onClick={ () => void handleSaveFile( false ) }
															isBusy={ savingFile }
															disabled={ savingFile || ! fileDirty || ! fileData?.writable }
														>
															{ __( 'Save File', 'alkamy-code-and-file-manager' ) }
														</Button>
													) }
													<Button
														size="compact"
														variant="secondary"
														onClick={ () => setEditorMaximized( ( m ) => ! m ) }
													>
														{ editorMaximized
															? __( 'Split view', 'alkamy-code-and-file-manager' )
															: __( 'Full width', 'alkamy-code-and-file-manager' ) }
													</Button>
													<Button
														size="compact"
														variant="tertiary"
														onClick={ () => {
															setSelectedFile( null );
															setEditorMaximized( false );
														} }
													>
														{ __( 'Close', 'alkamy-code-and-file-manager' ) }
													</Button>
												</div>
											</div>

											<div className="alkamy-cfm-files__editor-body">
												{ loadingFile ? (
													<div className="alkamy-cfm-loading">
														<Spinner />
													</div>
												) : ! fileData ? null : isImage ? (
													<div className="alkamy-cfm-files__image-preview">
														<img
															src={ downloadUrl( rootId, selectedFile ) }
															alt={ fileData.name }
														/>
													</div>
												) : fileData.too_large ? (
													<div className="alkamy-cfm-files__binary">
														<p>
															{ sprintf(
																/* translators: %s: file size */
																__( 'File is %s — too large to edit inline.', 'alkamy-code-and-file-manager' ),
																fmtSize( fileData.size )
															) }
														</p>
														<Button
															variant="primary"
															href={ downloadUrl( rootId, selectedFile ) }
														>
															{ __( 'Download file', 'alkamy-code-and-file-manager' ) }
														</Button>
													</div>
												) : fileData.binary ? (
													<div className="alkamy-cfm-files__binary">
														<p>
															{ sprintf(
																/* translators: 1: mime type, 2: file size */
																__( 'Binary file (%1$s, %2$s).', 'alkamy-code-and-file-manager' ),
																fileData.mime || 'application/octet-stream',
																fmtSize( fileData.size )
															) }
														</p>
														<Button
															variant="primary"
															href={ downloadUrl( rootId, selectedFile ) }
														>
															{ __( 'Download file', 'alkamy-code-and-file-manager' ) }
														</Button>
													</div>
												) : (
													<CodeMirrorEditor
														value={ editedContent }
														language={ languageFromExtension( fileData.ext ) }
														onChange={ ( val ) => {
															setEditedContent( val );
															setFileDirty( true );
														} }
														onSave={ () => {
															if ( fileDirty && ! savingFile && fileData.writable ) {
																void handleSaveFile( false );
															}
														} }
														readOnly={ ! fileData.writable }
														minHeight="520px"
														label={
															fileData.writable
																? __( 'Cmd/Ctrl+S to save', 'alkamy-code-and-file-manager' )
																: __( 'Read-only on disk', 'alkamy-code-and-file-manager' )
														}
													/>
												) }
											</div>

											{ fileData && (
												<div className="alkamy-cfm-files__editor-foot">
													<span>{ fmtSize( fileData.size ) }</span>
													{ fileData.mime && <span>{ fileData.mime }</span> }
													<a
														href={ downloadUrl( rootId, selectedFile ) }
														className="alkamy-cfm-files__download-link"
													>
														{ __( 'Download', 'alkamy-code-and-file-manager' ) }
													</a>
												</div>
											) }
										</div>
									) }
								</div>
							</>
						) }
					</div>
				) }
			</Page>

			<PluginFooter version={ boot.version } />

			{ showRootsModal && (
				<Modal
					title={ __( 'Manage Jailed Roots', 'alkamy-code-and-file-manager' ) }
					onRequestClose={ () => ! savingRoots && setShowRootsModal( false ) }
					className="alkamy-cfm-modal"
				>
					<p className="alkamy-cfm-muted">
						{ __(
							'Every File Editor request resolves through realpath() and is strictly jailed inside one of these directories.',
							'alkamy-code-and-file-manager'
						) }
					</p>
					<div className="alkamy-cfm-roots-editor">
						{ rootsDraft.map( ( row, idx ) => (
							<div key={ idx } className="alkamy-cfm-roots-editor__row">
								<TextControl
									label={ __( 'Label', 'alkamy-code-and-file-manager' ) }
									value={ row.label }
									onChange={ ( val ) =>
										setRootsDraft( ( prev ) =>
											prev.map( ( r, i ) => ( i === idx ? { ...r, label: val } : r ) )
										)
									}
									__next40pxDefaultSize
									__nextHasNoMarginBottom
								/>
								<TextControl
									label={ __( 'Absolute path', 'alkamy-code-and-file-manager' ) }
									value={ row.path }
									onChange={ ( val ) =>
										setRootsDraft( ( prev ) =>
											prev.map( ( r, i ) => ( i === idx ? { ...r, path: val } : r ) )
										)
									}
									__next40pxDefaultSize
									__nextHasNoMarginBottom
								/>
								<Button
									size="compact"
									isDestructive
									variant="tertiary"
									onClick={ () =>
										setRootsDraft( ( prev ) => prev.filter( ( _, i ) => i !== idx ) )
									}
								>
									{ __( 'Remove', 'alkamy-code-and-file-manager' ) }
								</Button>
							</div>
						) ) }
						<Button
							size="compact"
							variant="secondary"
							onClick={ () =>
								setRootsDraft( ( prev ) => [ ...prev, { label: '', path: '' } ] )
							}
						>
							{ __( 'Add root', 'alkamy-code-and-file-manager' ) }
						</Button>
					</div>
					<div className="alkamy-cfm-modal__footer">
						<Button
							variant="tertiary"
							onClick={ () => setShowRootsModal( false ) }
							disabled={ savingRoots }
						>
							{ __( 'Cancel', 'alkamy-code-and-file-manager' ) }
						</Button>
						<Button
							variant="primary"
							onClick={ () => void handleSaveRoots() }
							isBusy={ savingRoots }
							disabled={ savingRoots }
						>
							{ __( 'Save roots', 'alkamy-code-and-file-manager' ) }
						</Button>
					</div>
				</Modal>
			) }

			{ createModal && (
				<Modal
					title={
						createModal === 'dir'
							? __( 'New Folder', 'alkamy-code-and-file-manager' )
							: __( 'New File', 'alkamy-code-and-file-manager' )
					}
					onRequestClose={ () => ! isBusyModal && setCreateModal( null ) }
				>
					<TextControl
						label={
							createModal === 'dir'
								? __( 'Folder name', 'alkamy-code-and-file-manager' )
								: __( 'File name', 'alkamy-code-and-file-manager' )
						}
						value={ createName }
						onChange={ setCreateName }
						placeholder={ createModal === 'dir' ? 'my-folder' : 'custom.css' }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					<div className="alkamy-cfm-modal__footer">
						<Button
							variant="tertiary"
							onClick={ () => setCreateModal( null ) }
							disabled={ isBusyModal }
						>
							{ __( 'Cancel', 'alkamy-code-and-file-manager' ) }
						</Button>
						<Button
							variant="primary"
							onClick={ () => void handleCreateEntry() }
							isBusy={ isBusyModal }
							disabled={ isBusyModal || ! createName.trim() }
						>
							{ __( 'Create', 'alkamy-code-and-file-manager' ) }
						</Button>
					</div>
				</Modal>
			) }

			{ renameTarget && (
				<Modal
					title={ __( 'Rename', 'alkamy-code-and-file-manager' ) }
					onRequestClose={ () => ! isBusyModal && setRenameTarget( null ) }
				>
					<TextControl
						label={ __( 'New name', 'alkamy-code-and-file-manager' ) }
						value={ renameValue }
						onChange={ setRenameValue }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					<div className="alkamy-cfm-modal__footer">
						<Button
							variant="tertiary"
							onClick={ () => setRenameTarget( null ) }
							disabled={ isBusyModal }
						>
							{ __( 'Cancel', 'alkamy-code-and-file-manager' ) }
						</Button>
						<Button
							variant="primary"
							onClick={ () => void handleRename() }
							isBusy={ isBusyModal }
							disabled={ isBusyModal || ! renameValue.trim() }
						>
							{ __( 'Rename', 'alkamy-code-and-file-manager' ) }
						</Button>
					</div>
				</Modal>
			) }

			{ chmodTarget && (
				<Modal
					title={ __( 'Change Permissions', 'alkamy-code-and-file-manager' ) }
					onRequestClose={ () => ! isBusyModal && setChmodTarget( null ) }
				>
					<TextControl
						label={ __( 'Octal mode (e.g. 644 or 755)', 'alkamy-code-and-file-manager' ) }
						value={ chmodValue }
						onChange={ setChmodValue }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					<div className="alkamy-cfm-modal__footer">
						<Button
							variant="tertiary"
							onClick={ () => setChmodTarget( null ) }
							disabled={ isBusyModal }
						>
							{ __( 'Cancel', 'alkamy-code-and-file-manager' ) }
						</Button>
						<Button
							variant="primary"
							onClick={ () => void handleChmod() }
							isBusy={ isBusyModal }
							disabled={ isBusyModal || ! chmodValue.trim() }
						>
							{ __( 'Apply', 'alkamy-code-and-file-manager' ) }
						</Button>
					</div>
				</Modal>
			) }

			{ deleteTarget && (
				<Modal
					title={ __( 'Delete permanently?', 'alkamy-code-and-file-manager' ) }
					onRequestClose={ () => ! isBusyModal && setDeleteTarget( null ) }
				>
					<p>
						{ sprintf(
							/* translators: %s: file or folder name */
							__( '"%s" will be permanently removed from disk. This cannot be undone.', 'alkamy-code-and-file-manager' ),
							deleteTarget.name
						) }
					</p>
					<div className="alkamy-cfm-modal__footer">
						<Button
							variant="tertiary"
							onClick={ () => setDeleteTarget( null ) }
							disabled={ isBusyModal }
						>
							{ __( 'Cancel', 'alkamy-code-and-file-manager' ) }
						</Button>
						<Button
							variant="primary"
							isDestructive
							onClick={ () => void handleConfirmDelete() }
							isBusy={ isBusyModal }
							disabled={ isBusyModal }
						>
							{ __( 'Delete permanently', 'alkamy-code-and-file-manager' ) }
						</Button>
					</div>
				</Modal>
			) }

			{ confirmSensitiveOpen && fileData && (
				<Modal
					title={ __( 'Confirm edit to core configuration file', 'alkamy-code-and-file-manager' ) }
					onRequestClose={ () => ! savingFile && setConfirmSensitiveOpen( false ) }
				>
					<p>
						{ sprintf(
							/* translators: %s: sensitive filename */
							__(
								'You are about to overwrite "%s". An invalid change can take the site offline. PHP syntax will still be verified before writing.',
								'alkamy-code-and-file-manager'
							),
							fileData.name
						) }
					</p>
					<div className="alkamy-cfm-modal__footer">
						<Button
							variant="tertiary"
							onClick={ () => setConfirmSensitiveOpen( false ) }
							disabled={ savingFile }
						>
							{ __( 'Cancel', 'alkamy-code-and-file-manager' ) }
						</Button>
						<Button
							variant="primary"
							isDestructive
							isBusy={ savingFile }
							disabled={ savingFile }
							onClick={ () => void handleSaveFile( true ) }
						>
							{ __( 'Confirm & Save', 'alkamy-code-and-file-manager' ) }
						</Button>
					</div>
				</Modal>
			) }
		</div>
	);
}
