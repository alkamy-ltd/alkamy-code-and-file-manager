export type SnippetLanguage = 'html' | 'css' | 'js' | 'php';
export type ScriptPosition =
	| 'header'
	| 'body'
	| 'footer'
	| 'admin_head'
	| 'admin_footer'
	| 'shortcode';
export type SnippetScope = 'frontend' | 'admin' | 'everywhere' | 'run_once';
export type JsMode = 'inline' | 'defer' | 'module';
export type AdminScreenName = 'snippets' | 'editor' | 'files' | 'tools';

export type ConditionRuleType =
	| 'page_ids'
	| 'post_type'
	| 'url_path'
	| 'wc_page'
	| 'user_logged_in'
	| 'user_role'
	| 'device'
	| 'schedule';

export interface ConditionRule {
	type: ConditionRuleType;
	operator: string;
	value: string;
}

export interface ConditionGroup {
	match: 'all' | 'any';
	rules: ConditionRule[];
}

export interface CircuitBreakerError {
	id?: string;
	title?: string;
	time: string;
	message: string;
	file: string;
	line: number;
}

export interface BootUrls {
	snippets: string;
	editor: string;
	newSnippet: string;
	files: string;
	tools: string;
	logs: string;
}

export interface OptionItem {
	value: string;
	label: string;
}

export interface BootPayload {
	screen: AdminScreenName;
	snippetId: number;
	restBase: string;
	restRoot: string;
	nonce: string;
	version: string;
	canWrite: boolean;
	safeMode: boolean;
	errorCount: number;
	woocommerceActive: boolean;
	postTypes: OptionItem[];
	roles: OptionItem[];
	urls: BootUrls;
}

export interface ScriptItem {
	id: string;
	slug: string;
	title: string;
	description: string;
	language: SnippetLanguage;
	postStatus: string;
	status: string;
	enabled: boolean;
	position: ScriptPosition;
	placement: ScriptPosition;
	scope: SnippetScope;
	priority: number;
	jsMode: JsMode;
	pages: string;
	pagesLabel: string;
	tags: string[];
	locked: boolean;
	conditions: ConditionGroup;
	code: string;
	error: CircuitBreakerError | null;
	filePath: string;
	shortcode: string;
	revisionsCount: number;
	version: string;
	editable: boolean;
	toggleable: boolean;
	editorUrl: string;
	editUrl: string;
	modified: string;
}

export interface ScriptDraft {
	title: string;
	description: string;
	language: SnippetLanguage;
	enabled: boolean;
	position: ScriptPosition;
	scope: SnippetScope;
	priority: number;
	jsMode: JsMode;
	pages: string;
	tags: string[];
	locked: boolean;
	conditions: ConditionGroup;
	code: string;
}

export interface RevisionItem {
	id: string;
	timestamp: string;
	author_id: number;
	author_name: string;
	note: string;
	title: string;
	language: SnippetLanguage;
	position: ScriptPosition;
	scope: SnippetScope;
	priority: number;
	js_mode: JsMode;
	pages: string;
	description: string;
	tags: string[];
	conditions: ConditionGroup;
	code: string;
}

export interface StatusPayload {
	version: string;
	safeMode: boolean;
	safeModeConstant: boolean;
	safeModeUrl: string;
	snippetsDir: string;
	snippetsDirWritable: boolean;
	totalSnippets: number;
	activeSnippets: number;
	lockedSnippets: number;
	byLanguage: Record< SnippetLanguage, number >;
	errors: CircuitBreakerError[];
	woocommerceActive: boolean;
}

export interface FileRoot {
	id: string;
	label: string;
	path: string;
	exists: boolean;
	writable: boolean;
}

export interface FileEntry {
	name: string;
	type: 'dir' | 'file';
	is_link: boolean;
	ext: string;
	size: number;
	mtime: number;
	perms: string;
	readable: boolean;
	writable: boolean;
	mime?: string;
	path?: string;
	match?: 'name' | 'content';
	snippet?: string;
}

export interface FileReadResult {
	root: string;
	path: string;
	name: string;
	size: number;
	mime: string;
	ext: string;
	mtime: number;
	writable: boolean;
	sensitive: boolean;
	binary: boolean;
	too_large: boolean;
	content: string;
}

declare global {
	interface Window {
		alkamyCfmBoot?: BootPayload;
	}
}
