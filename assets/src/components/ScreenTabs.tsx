import { __ } from '@wordpress/i18n';
import type { AdminScreenName, BootPayload } from '../types';

export function ScreenTabs( {
	boot,
	active,
}: {
	boot: BootPayload;
	active: AdminScreenName;
} ) {
	const tabs: Array< {
		id: AdminScreenName;
		label: string;
		href: string;
		badge?: number;
	} > = [
		{
			id: 'snippets',
			label: __( 'Snippets', 'alkamy-code-and-file-manager' ),
			href: boot.urls.snippets,
		},
		{
			id: 'files',
			label: __( 'File Editor', 'alkamy-code-and-file-manager' ),
			href: boot.urls.files,
		},
		{
			id: 'tools',
			label: __( 'Tools & Safety', 'alkamy-code-and-file-manager' ),
			href: boot.urls.tools,
			badge: boot.errorCount > 0 ? boot.errorCount : undefined,
		},
	];

	return (
		<nav
			className="alkamy-cfm-tabs"
			aria-label={ __( 'Code Manager sections', 'alkamy-code-and-file-manager' ) }
		>
			{ tabs.map( ( tab ) => {
				const isCurrent =
					active === tab.id || ( active === 'editor' && tab.id === 'snippets' );
				return (
					<a
						key={ tab.id }
						href={ tab.href }
						className={ `alkamy-cfm-tabs__item ${ isCurrent ? 'is-active' : '' }` }
						aria-current={ isCurrent ? 'page' : undefined }
					>
						<span>{ tab.label }</span>
						{ tab.badge !== undefined && (
							<span className="alkamy-cfm-tabs__badge">{ tab.badge }</span>
						) }
					</a>
				);
			} ) }
		</nav>
	);
}
