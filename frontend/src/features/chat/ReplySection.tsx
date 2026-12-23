import { useEffect, useState } from 'react';
import { Button } from '../../components/Button';
import { Icon } from '../../components/Icons';
import { useUiTranslation } from '../../lib/ui-locale';
import type { VerifiedAnswerBlock } from './chat.api';

export function ReplySection({ block }: { block: VerifiedAnswerBlock }) {
    const { locale } = useUiTranslation();
    const [state, setState] = useState<'idle' | 'copying' | 'copied' | 'error'>('idle');
    const it = locale === 'it';
    const language = new Intl.DisplayNames([locale], { type: 'language' }).of(block.language!);
    const draft = block.section === 'draft';
    const label = draft ? (it ? 'Risposta da inviare' : 'Reply to send')
        : block.section === 'translation' ? (it ? 'Traduzione' : 'Translation')
        : (it ? 'Perché questa risposta' : 'Why this reply');

    useEffect(() => {
        if (state !== 'copied') return;
        const timer = setTimeout(() => setState('idle'), 2000);
        return () => clearTimeout(timer);
    }, [state]);

    async function copy() {
        setState('copying');
        try {
            await navigator.clipboard.writeText(block.text);
            setState('copied');
        } catch {
            setState('error');
        }
    }

    return <section className={draft ? 'reply-section reply-draft' : 'reply-section'} aria-label={label}>
        <header>
            <strong>{label}{block.section !== 'explanation' && <span> · {language}</span>}</strong>
            {draft && <Button type="button" size="sm" variant="secondary" busy={state === 'copying'} onClick={copy}
                leadingIcon={state === 'copied' ? <Icon.Check size={14} /> : <Icon.Copy size={14} />}>
                <span aria-live="polite">{state === 'copied' ? (it ? 'Copiata' : 'Copied') : (it ? 'Copia risposta' : 'Copy reply')}</span>
            </Button>}
        </header>
        <div lang={block.language}>{block.text}</div>
        {state === 'error' && <small role="alert">{it ? 'Copia non disponibile. Seleziona il testo e copialo manualmente.' : 'Copy unavailable. Select the text and copy it manually.'}</small>}
    </section>;
}
