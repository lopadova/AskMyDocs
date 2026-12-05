import * as Popover from '@radix-ui/react-popover';
import { useId, useRef, useState, type FormEvent } from 'react';
import { Button } from '../../components/Button';
import { Icon } from '../../components/Icons';
import { Badge } from '../../components/ui/badge';
import { Card, CardAction, CardContent, CardDescription, CardFooter, CardHeader, CardIcon, CardTitle } from '../../components/ui/card';
import { FormField } from '../../components/ui/form-field';
import { Input } from '../../components/ui/input';
import { SelectField, SelectOption } from '../../components/ui/select-field';
import { Textarea } from '../../components/ui/textarea';
import { useUiTranslation } from '../../lib/ui-locale';
import './cards-and-forms-foundations.css';

const INITIAL_CHAT = { provider: 'OpenRouter', model: 'openai/gpt-4o-mini' };
const PROVIDERS = ['OpenRouter', 'OpenAI', 'Anthropic'];

export function CardsAndFormsFoundations() {
    const { t } = useUiTranslation();

    return <section id="cards-and-forms" className="button-demo-section field-foundations" aria-labelledby="cards-and-forms-title">
        <header className="field-foundations-heading">
            <h2 id="cards-and-forms-title">{t('Cards and forms')}</h2>
            <p>{t('Edit the chat example to see validation, a saved value and its source. The examples use sample data.')}</p>
        </header>
        <div className="field-foundations-recipes">
            <EditableChatExample />
            <DeploymentExample />
        </div>
        <section className="field-foundations-group" aria-labelledby="field-patterns-title">
            <h3 id="field-patterns-title">{t('Field patterns and states')}</h3>
            <div className="field-foundations-patterns">
                <div className="field-foundations-sample">
                    <div className="field-foundations-meta">
                        <Icon.Api size={16} aria-hidden="true" />
                        <Badge variant="outline">{t('Key configured')}</Badge>
                    </div>
                    <FormField label={t('API key')} help={t('A replacement field starts empty. Use sample text in this preview.')}>
                        {(control) => <Input {...control} type="password" dir="ltr" autoComplete="new-password" spellCheck={false} />}
                    </FormField>
                </div>
                <div className="field-foundations-sample">
                    <Badge variant="outline">{t('Read only')}</Badge>
                    <FormField label={t('Deployment note')} help={t('This text can be selected and copied.')}>
                        {(control) => <Textarea {...control} rows={2} defaultValue={t('The vector index is managed by deployment.')} readOnly />}
                    </FormField>
                </div>
                <div className="field-foundations-sample">
                    <div className="field-foundations-meta">
                        <Button busy>{t('Saving changes')}</Button>
                    </div>
                    <FormField label={t('Retrieval limit')} help={t('Editing resumes when the request finishes.')}>
                        {(control) => <Input {...control} type="number" defaultValue={8} disabled />}
                    </FormField>
                </div>
            </div>
        </section>
        <section className="field-foundations-group" aria-labelledby="field-tokens-title">
            <h3 id="field-tokens-title">{t('Tokens and spacing')}</h3>
            <dl className="field-foundations-tokens">
                {([
                    ['Card surface', '--card'],
                    ['Field border', '--input'],
                    ['Focus ring', '--ring'],
                    ['Help text', '--muted-foreground'],
                ] as const).map(([label, token]) => <div key={token}>
                    <dt><span className="field-foundations-swatch" style={{ backgroundColor: `var(${token})` }} aria-hidden="true" />{t(label)}</dt>
                    <dd><code>{token}</code></dd>
                </div>)}
            </dl>
            <p className="field-foundations-caption">{t('8 px between field elements, 16 px between fields, 40 px minimum control height and 44 px on touch.')}</p>
        </section>
    </section>;
}

function EditableChatExample() {
    const { t } = useUiTranslation();
    const [draft, setDraft] = useState(INITIAL_CHAT);
    const [override, setOverride] = useState<typeof INITIAL_CHAT | null>(null);
    const [feedback, setFeedback] = useState<'idle' | 'invalid' | 'saved' | 'reset'>('idle');
    const modelInput = useRef<HTMLInputElement>(null);
    const effective = override ?? INITIAL_CHAT;
    const dirty = draft.provider !== effective.provider || draft.model !== effective.model;
    const optionsLabel = t('Example options');

    function save(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const model = draft.model.trim();
        if (model === '') {
            setFeedback('invalid');
            modelInput.current?.focus();
            return;
        }
        setDraft({ ...draft, model });
        setOverride({ ...draft, model });
        setFeedback('saved');
    }

    function reset() {
        setDraft(INITIAL_CHAT);
        setOverride(null);
        setFeedback('reset');
    }

    return <form className="field-foundations-form" onSubmit={save} noValidate aria-labelledby="sample-chat-title" autoComplete="off">
        <Card variant="settings">
            <CardHeader>
                <CardIcon><Icon.Sliders size={18} /></CardIcon>
                <CardTitle><h3 id="sample-chat-title">{t('Default chat')}</h3></CardTitle>
                <CardAction>
                    <Popover.Root>
                        <Popover.Trigger asChild>
                            <Button variant="quiet" size="sm" iconOnly aria-label={optionsLabel} title={optionsLabel}>
                                <Icon.MoreH size={16} aria-hidden="true" />
                            </Button>
                        </Popover.Trigger>
                        <Popover.Portal>
                            <Popover.Content className="field-foundations-options" sideOffset={6} align="end" aria-label={optionsLabel}>
                                <Popover.Close asChild>
                                    <Button variant="quiet" onClick={reset}>{t('Reset example')}</Button>
                                </Popover.Close>
                            </Popover.Content>
                        </Popover.Portal>
                    </Popover.Root>
                </CardAction>
                <CardDescription>{t('Choose the provider and model for the example.')}</CardDescription>
            </CardHeader>
            <CardContent className="field-foundations-fields">
                <div className="field-foundations-effective">
                    <Badge variant="outline">{t(override ? 'Database override' : 'Environment')}</Badge>
                    <span>{t('Effective · {value}', { value: effective.provider })} · <bdi>{effective.model}</bdi></span>
                </div>
                <FormField label={t('Chat provider')} required>
                    {(control) => <SelectField {...control} value={draft.provider} onValueChange={(provider) => {
                        setDraft({ ...draft, provider });
                        setFeedback('idle');
                    }}>
                        {PROVIDERS.map((provider) => <SelectOption key={provider} value={provider}>{provider}</SelectOption>)}
                    </SelectField>}
                </FormField>
                <FormField label={t('Default text model')} help={t('Enter a model identifier, for example openai/gpt-4o-mini.')}
                    error={feedback === 'invalid' ? t('Enter a model identifier before saving.') : undefined} required>
                    {(control) => <Input {...control} ref={modelInput} dir="ltr" spellCheck={false} value={draft.model}
                        onChange={(event) => {
                            setDraft({ ...draft, model: event.target.value });
                            setFeedback('idle');
                        }} />}
                </FormField>
                <div className="field-foundations-feedback" role="status">
                    {feedback === 'saved' && t('Example saved. The effective value has been updated.')}
                    {feedback === 'reset' && t('The example is back to its starting values.')}
                </div>
            </CardContent>
            <CardFooter align="spread">
                <Button variant="secondary" disabled={!dirty} onClick={() => {
                    setDraft(effective);
                    setFeedback('idle');
                }}>{t('Discard changes')}</Button>
                <Button type="submit" variant="primary">{t('Save example')}</Button>
            </CardFooter>
        </Card>
    </form>;
}

function DeploymentExample() {
    const { t } = useUiTranslation();
    const [showNotes, setShowNotes] = useState(false);
    const notesId = useId();

    return <Card variant="settings" role="region" aria-labelledby="sample-deploy-title">
        <CardHeader>
            <CardIcon><Icon.Settings size={18} /></CardIcon>
            <CardTitle><h3 id="sample-deploy-title">{t('Managed by deployment')}</h3></CardTitle>
            <CardDescription>{t('Check the values in use before planning a deployment or reindexing.')}</CardDescription>
        </CardHeader>
        <CardContent className="field-foundations-fields">
            <Badge variant="outline">{t('Read only')}</Badge>
            <dl className="field-foundations-diagnostics">
                <div><dt>{t('Embedding model')}</dt><dd><bdi>text-embedding-3-small</bdi><Badge variant="outline">{t('Environment')}</Badge></dd></div>
                <div><dt>{t('Expected vector dimensions')}</dt><dd><bdi>1536</bdi><Badge variant="outline">{t('Configuration default')}</Badge></dd></div>
            </dl>
            <p id={notesId} hidden={!showNotes} className="field-foundations-caption">
                {t('Review model and dimensions together before rebuilding the index.')}
            </p>
        </CardContent>
        <CardFooter align="end">
            <Button variant="secondary" aria-expanded={showNotes} aria-controls={notesId} onClick={() => setShowNotes(!showNotes)}>
                {t(showNotes ? 'Hide guidance' : 'Show guidance')}
            </Button>
        </CardFooter>
    </Card>;
}
