import { useRef, useState, type FormEvent } from 'react';
import { Button } from '../../components/Button';
import { Icon } from '../../components/Icons';
import { Badge } from '../../components/ui/badge';
import { Card, CardContent, CardDescription, CardFooter, CardHeader } from '../../components/ui/card';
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

    return <form className="field-foundations-form" onSubmit={save} noValidate aria-labelledby="sample-chat-title" autoComplete="off">
        <Card variant="settings">
            <CardHeader>
                <div className="field-foundations-card-title">
                    <Icon.Sliders size={18} aria-hidden="true" />
                    <h3 id="sample-chat-title">{t('Default chat')}</h3>
                </div>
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
            </CardContent>
            <CardFooter className="field-foundations-actions">
                <Button type="submit" variant="primary">{t('Save example')}</Button>
                <Button variant="quiet" onClick={() => {
                    setDraft(INITIAL_CHAT);
                    setOverride(null);
                    setFeedback('reset');
                }}>{t('Reset example')}</Button>
                <div className="field-foundations-feedback" role="status">
                    {feedback === 'saved' && t('Example saved. The effective value has been updated.')}
                    {feedback === 'reset' && t('The example is back to its starting values.')}
                </div>
            </CardFooter>
        </Card>
    </form>;
}

function DeploymentExample() {
    const { t } = useUiTranslation();

    return <Card variant="settings" role="region" aria-labelledby="sample-deploy-title">
        <CardHeader>
            <div className="field-foundations-card-title">
                <Icon.Settings size={18} aria-hidden="true" />
                <h3 id="sample-deploy-title">{t('Managed by deployment')}</h3>
                <Badge variant="outline">{t('Read only')}</Badge>
            </div>
            <CardDescription>{t('Check the values in use before planning a deployment or reindexing.')}</CardDescription>
        </CardHeader>
        <CardContent>
            <dl className="field-foundations-diagnostics">
                <div><dt>{t('Embedding model')}</dt><dd><bdi>text-embedding-3-small</bdi><Badge variant="outline">{t('Environment')}</Badge></dd></div>
                <div><dt>{t('Expected vector dimensions')}</dt><dd><bdi>1536</bdi><Badge variant="outline">{t('Configuration default')}</Badge></dd></div>
            </dl>
        </CardContent>
        <CardFooter className="field-foundations-caption">{t('Review model and dimensions together before rebuilding the index.')}</CardFooter>
    </Card>;
}
