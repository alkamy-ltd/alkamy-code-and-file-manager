import { __ } from '@wordpress/i18n';

function AlkamyWordmark() {
	return (
		<svg
			xmlns="http://www.w3.org/2000/svg"
			viewBox="0 -820 6990 945"
			height="12"
			width="89"
			className="alkamy-cfm-footer__logo"
			role="img"
			aria-label="Alkamy"
		>
			<g transform="translate(-52.275 -871.25) scale(10.455)">
				<circle cx="14" cy="14" r="9" fill="#16161A" />
				<circle cx="50" cy="14" r="9" fill="#16161A" />
				<circle cx="86" cy="14" r="9" fill="#16161A" />
				<circle cx="14" cy="50" r="9" fill="#16161A" />
				<circle cx="50" cy="50" r="12.5" fill="#9A6F1E" />
				<circle cx="86" cy="50" r="9" fill="#16161A" />
				<circle cx="14" cy="86" r="9" fill="#16161A" />
				<circle cx="50" cy="86" r="9" fill="#16161A" />
				<circle cx="86" cy="86" r="9" fill="#16161A" />
			</g>
			<g transform="translate(1603.1 0)">
				<path
					transform="scale(1 -1)"
					d="M13.9998 0 284.8001 697H363.8007L634.4009 0H523.4L325.2004 549.3987L125.8007 0ZM174.0005 154.7994 205.4008 246.0002H443.2L476.6002 154.7994Z"
					fill="#16161A"
				/>
				<path
					transform="translate(949 0) scale(1 -1)"
					d="M74.9998 0V697H176.8006V91.2007H483.6003V0Z"
					fill="#16161A"
				/>
				<path
					transform="translate(1747 0) scale(1 -1)"
					d="M155.4005 217.9998V347.2008L488.7996 697H625.4008ZM74.9998 0V697H176.8006V0ZM507.7997 0 276.2001 366.9995 352.4007 437.6001 627.4008 0Z"
					fill="#16161A"
				/>
				<path
					transform="translate(2691 0) scale(1 -1)"
					d="M13.9998 0 284.8001 697H363.8007L634.4009 0H523.4L325.2004 549.3987L125.8007 0ZM174.0005 154.7994 205.4008 246.0002H443.2L476.6002 154.7994Z"
					fill="#16161A"
				/>
				<path
					transform="translate(3640 0) scale(1 -1)"
					d="M74.9998 0V697H224.801L432.0002 161.0009H413.6001L620.7994 697H769.8006V0H667.9998V578.599L676.5999 577.199L472.4006 59.8H373.1998L168.2005 577.199L176.8006 578.599V0Z"
					fill="#16161A"
				/>
				<path
					transform="translate(4785 0) scale(1 -1)"
					d="M254.9998 0V270.2001L9.1998 697H125.2008L302.8002 371.8009L484.5997 697H600.2006L356.8007 270.2001V0Z"
					fill="#16161A"
				/>
			</g>
		</svg>
	);
}

export function PluginFooter( { version }: { version?: string } ) {
	return (
		<footer className="alkamy-cfm-footer">
			<div className="alkamy-cfm-footer__brand">
				<AlkamyWordmark />
				<span className="alkamy-cfm-footer__divider" aria-hidden="true" />
				<span className="alkamy-cfm-footer__plugin">
					{ __( 'Code & File Manager', 'alkamy-code-and-file-manager' ) }
				</span>
			</div>
			{ version && (
				<span className="alkamy-cfm-footer__version">{ `v${ version }` }</span>
			) }
		</footer>
	);
}
