import { createContext, useContext, useEffect, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { useRouterState } from '@tanstack/react-router';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import * as Dialog from '@radix-ui/react-dialog';
import { MessageSquareText, X } from 'lucide-react';
import { Button } from '../../components/Button';
import { useAuthStore } from '../../lib/auth-store';
import { useUiTranslation } from '../../lib/ui-locale';
import {
    assistantError, listAssistantTurns, resetAssistantTurns, submitAssistantTurn,
    type SidebarSession, type SidebarSubmission,
} from './platform-assistant.api';
import { PAGE_GUIDES, PLATFORM_GUIDES, type GuideId } from './platform-guides';
import './platform-assistant.css';

const AssistantContext = createContext<{
    active: boolean;
    open: boolean;
    desktop: boolean;
    show: (trigger: HTMLElement) => void;
} | null>(null);

export function PlatformAssistantButton({ compact = false }: { compact?: boolean }) {
    const assistant = useContext(AssistantContext);
    const { t } = useUiTranslation();
    if (!assistant?.active) return null;
    const label = t('Ask the page assistant');

    const iconOnly = compact && (!assistant.desktop || assistant.open);

    return <Button variant={compact ? 'quiet' : 'secondary'} iconOnly={iconOnly} size="sm"
        title={label} aria-label={label} aria-expanded={assistant.open}
        aria-controls={assistant.open ? 'platform-assistant' : undefined}
        aria-haspopup={assistant.desktop ? undefined : 'dialog'}
        leadingIcon={iconOnly ? undefined : <MessageSquareText size={16} />}
        onClick={(event) => assistant.show(event.currentTarget)}>
        {iconOnly ? <MessageSquareText size={17} aria-hidden /> : (compact ? t('Page assistant') : label)}
    </Button>;
}

export function PlatformAssistantLayout({ children }: { children: ReactNode }) {
    const userId = useAuthStore((state) => state.permissions.includes('platform.admin') ? state.user?.id : undefined);
    const pathname = useRouterState({ select: (state) => state.location.pathname });

    if (userId === undefined) return <>{children}</>;

    return <AuthorizedAssistant key={userId} userId={userId} guide={PAGE_GUIDES[pathname.replace(/\/$/, '')]}>
        {children}
    </AuthorizedAssistant>;
}

function AuthorizedAssistant({ children, guide, userId }: { children: ReactNode; guide?: GuideId; userId: number }) {
    const { t } = useUiTranslation();
    const [open, setOpen] = useState(false);
    const [desktop, setDesktop] = useState(() => window.matchMedia?.('(min-width: 1100px)').matches ?? false);
    const trigger = useRef<HTMLElement | null>(null);
    const followingSource = useRef(false);
    const heading = useRef<HTMLHeadingElement>(null);

    useEffect(() => {
        const media = window.matchMedia?.('(min-width: 1100px)');
        if (!media) return;
        const change = () => setDesktop(media.matches);
        media.addEventListener('change', change);
        return () => media.removeEventListener('change', change);
    }, []);

    const visible = open && guide !== undefined;
    useEffect(() => {
        if (visible && desktop) heading.current?.focus();
    }, [desktop, visible]);

    function restoreFocus() {
        if (trigger.current?.isConnected) trigger.current.focus();
    }

    function close() {
        setOpen(false);
        if (desktop) restoreFocus();
    }

    const panel = guide && visible
        ? <AssistantPanel userId={userId} guide={guide} close={close} heading={heading}
            onFollowSource={desktop ? undefined : () => { followingSource.current = true; setOpen(false); }} />
        : null;

    return <AssistantContext.Provider value={{
        active: guide !== undefined,
        open: visible,
        desktop,
        show: (origin) => {
            trigger.current = origin;
            followingSource.current = false;
            setOpen(true);
            if (visible && desktop) heading.current?.focus();
        },
    }}>
        <div className={visible && desktop ? 'platform-assistant-layout open' : 'platform-assistant-layout'}>
            {children}
            {desktop ? (panel && <aside id="platform-assistant" className="platform-assistant" aria-labelledby="platform-assistant-title"
                onKeyDown={(event) => { if (event.key === 'Escape') close(); }}>{panel}</aside>)
                : <Dialog.Root open={visible} onOpenChange={(value) => { if (!value) close(); }}>
                    <Dialog.Portal>
                        <Dialog.Overlay className="platform-assistant-overlay" />
                        <Dialog.Content id="platform-assistant" className="platform-assistant platform-assistant-drawer"
                            onCloseAutoFocus={(event) => {
                                event.preventDefault();
                                if (!followingSource.current) restoreFocus();
                            }}>
                            <Dialog.Title className="sr-only">{t('Page assistant')}</Dialog.Title>
                            <Dialog.Description className="sr-only">{t('Ask about the AskMyDocs page you are viewing.')}</Dialog.Description>
                            {panel}
                        </Dialog.Content>
                    </Dialog.Portal>
                </Dialog.Root>}
        </div>
    </AssistantContext.Provider>;
}

const ERRORS = {
    session: 'The assistant session changed. Check the conversation and try again.',
    access: 'You no longer have access to this assistant.',
    rate: 'Too many questions. Wait a moment and try again.',
    failed: 'The assistant could not complete the request. Try again.',
} as const;

function AssistantPanel({ userId, guide, close, heading, onFollowSource }: {
    userId: number;
    guide: GuideId;
    close: () => void;
    onFollowSource?: () => void;
    heading: React.RefObject<HTMLHeadingElement | null>;
}) {
    const { t, locale } = useUiTranslation();
    const content = PLATFORM_GUIDES[guide][locale];
    const queryClient = useQueryClient();
    const key = ['platform-assistant', userId] as const;
    const conversation = useQuery({
        queryKey: key,
        queryFn: ({ signal }) => listAssistantTurns(undefined, signal),
        retry: false,
        refetchInterval: (query) => query.state.data?.turns.some((turn) => turn.status === 'processing') ? 1500 : false,
    });
    const current = conversation.isError && assistantError(conversation.error) === 'access' ? undefined : conversation.data;
    const [olderHistory, setOlderHistory] = useState<SidebarSession | null>(null);
    const earlier = olderHistory && olderHistory.session_id === current?.session_id ? olderHistory : null;
    const recentIds = new Set(current?.turns.map((turn) => turn.id));
    const turns = [...(earlier?.turns.filter((turn) => !recentIds.has(turn.id)) ?? []), ...(current?.turns ?? [])];
    const nextCursor = earlier ? earlier.next_cursor : current?.next_cursor;
    const [draft, setDraft] = useState('');
    const [busy, setBusy] = useState<'send' | 'reset' | 'older' | null>(null);
    const [error, setError] = useState<keyof typeof ERRORS | null>(null);
    const [confirm, setConfirm] = useState(false);
    const pending = useRef<SidebarSubmission | null>(null);
    const textarea = useRef<HTMLTextAreaElement>(null);
    const scroll = useRef<HTMLDivElement>(null);
    const newestTurn = useRef<HTMLDivElement>(null);
    const lastTurn = current?.turns.at(-1)?.id;
    const lastStatus = current?.turns.at(-1)?.status;
    const processing = current?.turns.some((turn) => turn.status === 'processing');
    const waitingForTurn = busy === 'send' && !processing;

    useEffect(() => {
        const body = scroll.current;
        if (!body) return;
        if (waitingForTurn) {
            body.scrollTop = body.scrollHeight;
        } else if (newestTurn.current) {
            const padding = Number.parseFloat(window.getComputedStyle(body).paddingTop);
            body.scrollTop += newestTurn.current.getBoundingClientRect().top - body.getBoundingClientRect().top - padding;
        }
    }, [lastTurn, lastStatus, waitingForTurn]);

    function reportError(cause: unknown) {
        const reason = assistantError(cause);
        if (reason === 'access') {
            queryClient.setQueryData<SidebarSession>(key, { session_id: null, turns: [], next_cursor: null });
            pending.current = null;
            setOlderHistory(null);
        }
        setError(reason);
        return reason;
    }

    async function send(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const message = draft.trim();
        if (!message || busy || processing || !current) return;
        const sessionId = current.session_id;

        if (pending.current?.message !== message || pending.current.session_id !== sessionId) {
            pending.current = { session_id: sessionId, message, client_message_id: crypto.randomUUID() };
        }
        const input = pending.current;
        setBusy('send');
        setError(null);
        try {
            await submitAssistantTurn(guide, input);
            pending.current = null;
            setDraft((current) => current.trim() === message ? '' : current);
            await conversation.refetch();
        } catch (cause) {
            if (reportError(cause) === 'session') await conversation.refetch();
        } finally {
            setBusy(null);
        }
    }

    async function loadOlder() {
        const before = nextCursor;
        if (before == null || busy) return;
        setBusy('older');
        setError(null);
        try {
            const older = await listAssistantTurns(before);
            if (queryClient.getQueryData<SidebarSession>(key)?.session_id === older.session_id) {
                setOlderHistory({ ...older, turns: [...older.turns, ...(earlier?.turns ?? [])] });
            } else {
                setOlderHistory(null);
                await conversation.refetch();
            }
        } catch (cause) {
            reportError(cause);
        } finally {
            setBusy(null);
        }
    }

    async function reset() {
        const sessionId = current?.session_id;
        if (!sessionId || busy) return;
        setBusy('reset');
        setError(null);
        try {
            await resetAssistantTurns(sessionId);
            pending.current = null;
            setDraft('');
            setOlderHistory(null);
            setConfirm(false);
            await conversation.refetch();
            textarea.current?.focus();
        } catch (cause) {
            reportError(cause);
        } finally {
            setBusy(null);
        }
    }

    return <>
        <header className="platform-assistant-header">
            <div>
                <h2 id="platform-assistant-title" ref={heading} tabIndex={-1}>{t('Page assistant')}</h2>
                <p>{content.label}</p>
            </div>
            <Button iconOnly size="sm" variant="quiet" aria-label={t('Close assistant')} onClick={close}><X size={18} /></Button>
        </header>
        <div className="platform-assistant-body" ref={scroll}>
            {conversation.isLoading && <p role="status">{t('Loading the conversation…')}</p>}
            {conversation.isError && <p role="alert">{t('Could not load the conversation.')}{' '}
                <Button size="sm" onClick={() => void conversation.refetch()}>{t('Retry')}</Button>
            </p>}
            {current?.turns.length === 0 && <div className="platform-assistant-intro">
                <p>{content.intro}</p>
                <ul>
                    {content.prompts.map((prompt) => <li key={prompt}>
                        <Button variant="secondary" size="sm" onClick={() => { setDraft(prompt); textarea.current?.focus(); }}>{prompt}</Button>
                    </li>)}
                </ul>
            </div>}
            {nextCursor != null && <Button size="sm" variant="quiet" busy={busy === 'older'}
                disabled={busy !== null} onClick={() => void loadOlder()}>{t('Load earlier messages')}</Button>}
            <div role="log" aria-label={t('Conversation')}>
                {turns.map((turn) => <div key={turn.id} ref={turn.id === lastTurn ? newestTurn : undefined} className="platform-assistant-turn">
                    {turn.message && <p className="platform-assistant-question">{turn.message}</p>}
                    {turn.status === 'processing' ? <p>{t('Preparing an answer…')}</p>
                        : turn.status === 'failed' ? <p>{t('This question could not be answered. You can ask again.')}</p>
                        : !turn.available ? <p>{t('This earlier answer is unavailable.')}</p>
                        : <div className="platform-assistant-answer">
                            <p>{turn.answer}</p>
                            {turn.sources.length > 0 && <ul aria-label={t('Guide sources')}>
                                {turn.sources.filter((source) => /^\/app\/system\/(?:runtime-settings|tenants|super-admins)(?:#guide-[a-z-]+)?$/.test(source.url))
                                    .map((source) => <li key={source.id}><a href={source.url} onClick={onFollowSource}>{source.title}</a></li>)}
                            </ul>}
                        </div>}
                </div>)}
            </div>
            {waitingForTurn && <p role="status">{t('Preparing an answer…')}</p>}
        </div>
        <footer className="platform-assistant-footer">
            {error && <p role="alert">{t(ERRORS[error])}</p>}
            {confirm && <fieldset className="platform-assistant-confirm">
                <legend>{t('Clear this assistant conversation?')}</legend>
                <Button size="sm" variant="danger" autoFocus busy={busy === 'reset'} onClick={() => void reset()}>{t('Clear conversation')}</Button>
                <Button size="sm" variant="quiet" disabled={busy === 'reset'} onClick={() => setConfirm(false)}>{t('Cancel')}</Button>
            </fieldset>}
            <form onSubmit={send} className="platform-assistant-compose">
                <label htmlFor="platform-assistant-question">{t('Ask about this page')}</label>
                <textarea id="platform-assistant-question" ref={textarea} value={draft} maxLength={3000} rows={3}
                    onChange={(event) => setDraft(event.currentTarget.value)}
                    aria-describedby="platform-assistant-privacy" />
                <p id="platform-assistant-privacy">{t('Keep credentials out of the conversation.')}</p>
                <div className="platform-assistant-actions">
                    <Button size="sm" variant="primary" type="submit" busy={busy === 'send'}
                        disabled={!draft.trim() || Boolean(processing) || busy !== null || !current}>{t('Send question')}</Button>
                    {current?.session_id && !confirm && <Button variant="quiet" size="sm" disabled={busy !== null || Boolean(processing)}
                        onClick={() => setConfirm(true)}>{t('New assistant conversation')}</Button>}
                </div>
            </form>
        </footer>
    </>;
}
