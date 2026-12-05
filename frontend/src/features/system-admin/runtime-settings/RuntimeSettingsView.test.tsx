import { afterEach, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { chooseSelectOption } from '@/test-utils/select';
import { setLocalUiLocale } from '../../../lib/ui-locale';
import { RuntimeSettingsView } from './RuntimeSettingsView';
import { changeRuntimeSetting, listDeploymentSettings, listRuntimeSettings, type RuntimeSetting } from './runtime-settings.api';

vi.mock('./runtime-settings.api', () => ({
    listRuntimeSettings: vi.fn(),
    listDeploymentSettings: vi.fn(),
    changeRuntimeSetting: vi.fn(),
}));

const credential: RuntimeSetting = { type: 'secret', source: 'db', fallback_source: 'env', revision: 'mock-revision', can_import: true };
const fallback = (type: RuntimeSetting['type'], value: RuntimeSetting['value'], extra: Partial<RuntimeSetting> = {}): RuntimeSetting => ({
    type, source: 'default', fallback_source: 'default', revision: null, can_import: false, value, fallback: value, ...extra,
});
const providers = ['openai', 'anthropic', 'gemini', 'openrouter', 'regolo'];
const fields: Record<string, RuntimeSetting> = {
    'ai.default': fallback('enum', 'openai', { options: providers }),
    ...Object.fromEntries(providers.flatMap((provider): Array<[string, RuntimeSetting]> => [
        [`ai.providers.${provider}.models.text.default`, fallback('model', `${provider}-fixture-model`)],
        [`ai.providers.${provider}.key`, { ...credential, source: 'absent', revision: null, can_import: false }],
    ])),
    'ai.providers.openai.key': credential,
    'ai.providers.openrouter.x_title': fallback('text', 'AskMyDocs'),
    'kb.chunking.overlap_tokens': fallback('int', 64, { min: 0, max: 256 }),
    'kb.embedding_cache.enabled': fallback('bool', true),
    'kb.embedding_cache.retention_days': fallback('int', 30),
    'kb.default_limit': fallback('int', 8),
    'kb.default_min_similarity': fallback('decimal', 0.3),
    'kb.reranking.enabled': fallback('bool', true),
    'kb.prompt.timezone': fallback('timezone', 'Europe/Rome'),
};

afterEach(() => {
    vi.resetAllMocks();
    localStorage.clear();
    window.history.replaceState(null, '', '/');
});

function mount(locale: 'it' | 'en', available = true, overrides: Record<string, RuntimeSetting> = {}) {
    setLocalUiLocale(locale);
    vi.mocked(listRuntimeSettings).mockResolvedValue({
        available, fields: { ...fields, ...overrides },
    });
    vi.mocked(listDeploymentSettings).mockResolvedValue({
        'ai.embeddings_model': { value: 'text-embedding-3-small', source: 'env', state: 'available' },
        'kb.sources.path_prefix': { value: null, source: 'env', state: 'hidden' },
        'kb.chunk_vector_dimensions': { value: 1536, source: 'schema', state: 'available' },
    });
    vi.mocked(changeRuntimeSetting).mockResolvedValue('ok');
    return render(<QueryClientProvider client={new QueryClient()}><RuntimeSettingsView /></QueryClientProvider>);
}

it('gives each of the 19 settings its own named form and footer inside the shared cards', async () => {
    mount('en');
    await screen.findByRole('region', { name: 'Default chat' });
    const forms = screen.getAllByRole('form');
    expect(forms).toHaveLength(19);
    for (const form of forms) {
        expect(within(form).getByRole('button', { name: 'Save' }).closest('[data-slot="card-footer"]'))
            .toHaveAttribute('data-align', 'end');
    }
    for (const title of [
        'How these settings work', 'Default chat', 'OpenAI', 'Anthropic', 'Google Gemini', 'OpenRouter',
        'Regolo', 'Knowledge Base settings', 'Managed by deployment',
    ]) {
        expect(screen.getByRole('region', { name: title })).toHaveAttribute('data-variant', 'settings');
    }
});

it('shows only credential provenance and requires explicit confirmation for import and reset', async () => {
    mount('en', true, {
        'ai.providers.openai.key': {
            ...credential, value: 'fixture-secret-must-not-render', fallback: 'fixture-fallback-must-not-render',
        },
    });
    const openAI = within(await screen.findByRole('region', { name: 'OpenAI' }));
    const card = within(openAI.getByRole('form', { name: 'API key' }));
    expect(card.getByLabelText('API key')).toHaveValue('');
    expect(card.getByText('Database override')).toBeVisible();
    expect(card.getByLabelText('API key')).toHaveAccessibleDescription(/Database override Key configured/);
    expect(document.body.innerHTML).not.toContain('fixture-secret-must-not-render');
    expect(document.body.innerHTML).not.toContain('fixture-fallback-must-not-render');

    fireEvent.click(card.getByRole('button', { name: 'Import into database' }));
    expect(changeRuntimeSetting).not.toHaveBeenCalled();
    const confirmation = card.getByRole('group', { name: 'Replace the database override?' });
    const confirmButton = within(confirmation).getByRole('button', { name: 'Confirm' });
    expect(confirmButton).toHaveFocus();
    fireEvent.click(confirmButton);
    await waitFor(() => expect(changeRuntimeSetting).toHaveBeenCalledWith(
        'ai.providers.openai.key', 'import', 'mock-revision', undefined,
    ));
    expect(await card.findByRole('status')).toHaveTextContent('Setting saved.');
    expect(card.getByRole('button', { name: 'Import into database' })).toHaveFocus();
    expect(card.getByLabelText('API key')).toHaveValue('');

    fireEvent.click(card.getByRole('button', { name: 'Return to environment value' }));
    let reset = within(card.getByRole('group', { name: 'Remove the database override?' }));
    fireEvent.click(reset.getByRole('button', { name: 'Cancel' }));
    expect(changeRuntimeSetting).toHaveBeenCalledTimes(1);
    expect(card.getByRole('button', { name: 'Return to environment value' })).toHaveFocus();

    fireEvent.click(card.getByRole('button', { name: 'Return to environment value' }));
    reset = within(card.getByRole('group', { name: 'Remove the database override?' }));
    fireEvent.click(reset.getByRole('button', { name: 'Confirm' }));
    await waitFor(() => expect(changeRuntimeSetting).toHaveBeenLastCalledWith(
        'ai.providers.openai.key', 'clear', 'mock-revision', undefined,
    ));
});

it('renders Italian copy, exposes native focusable field help and saves false', async () => {
    mount('it');
    expect(await screen.findByRole('heading', { name: 'Impostazioni runtime della piattaforma' })).toBeVisible();
    const card = within(await screen.findByRole('form', { name: 'Riusa gli embedding' }));
    const help = card.getByRole('button', { name: 'Informazioni su Riusa gli embedding' });
    help.focus();
    expect(help).toHaveFocus();
    fireEvent.click(help);
    expect(help).toHaveAttribute('aria-expanded', 'true');
    expect(card.getByText(/Si applica a richieste e job/)).toBeVisible();
    fireEvent.keyDown(help, { key: 'Escape' });
    expect(help).toHaveAttribute('aria-expanded', 'false');

    await chooseSelectOption(card.getByRole('combobox', { name: 'Riusa gli embedding' }), 'false');
    fireEvent.click(card.getByRole('button', { name: 'Salva' }));
    await waitFor(() => expect(changeRuntimeSetting).toHaveBeenCalledWith('kb.embedding_cache.enabled', 'set', null, false));
    expect(await card.findByRole('status')).toHaveTextContent('Impostazione salvata.');
});

it('requires an explicit provider selection for an unrecognised value and preserves zero and blank text', async () => {
    mount('en', true, { 'ai.default': fallback('enum', 'retired-provider', { options: providers }) });
    const chat = within(await screen.findByRole('form', { name: 'Default chat provider' }));
    const provider = chat.getByRole('combobox', { name: 'Default chat provider' });
    expect(provider).toHaveTextContent('Choose a provider');
    fireEvent.click(chat.getByRole('button', { name: 'Save' }));
    expect(changeRuntimeSetting).not.toHaveBeenCalled();
    expect(chat.getByRole('alert')).toHaveTextContent('Enter a value that matches the required format and range.');
    expect(provider).toHaveFocus();
    await chooseSelectOption(provider, 'openrouter');
    fireEvent.click(chat.getByRole('button', { name: 'Save' }));
    await waitFor(() => expect(changeRuntimeSetting).toHaveBeenCalledWith('ai.default', 'set', null, 'openrouter'));

    const overlap = within(screen.getByRole('form', { name: 'Markdown chunk overlap' }));
    fireEvent.change(overlap.getByRole('spinbutton'), { target: { value: '0' } });
    fireEvent.click(overlap.getByRole('button', { name: 'Save' }));
    await waitFor(() => expect(changeRuntimeSetting).toHaveBeenCalledWith('kb.chunking.overlap_tokens', 'set', null, 0));

    const title = within(screen.getByRole('form', { name: 'OpenRouter application name' }));
    fireEvent.change(title.getByRole('textbox'), { target: { value: '' } });
    fireEvent.click(title.getByRole('button', { name: 'Save' }));
    await waitFor(() => expect(changeRuntimeSetting).toHaveBeenCalledWith('ai.providers.openrouter.x_title', 'set', null, ''));
});

it('keeps an invalid draft with inline feedback and refreshes the revision after a conflict', async () => {
    mount('en');
    const timeZone = within(await screen.findByRole('form', { name: 'Knowledge prompt time zone' }));
    const input = timeZone.getByRole('textbox');
    const save = timeZone.getByRole('button', { name: 'Save' });
    vi.mocked(changeRuntimeSetting).mockResolvedValueOnce('invalid');
    fireEvent.change(input, { target: { value: 'Invalid/Place' } });
    fireEvent.click(save);
    expect(await timeZone.findByRole('alert')).toHaveTextContent('Enter a value that matches the required format and range.');
    expect(input).toHaveValue('Invalid/Place');
    expect(input).toHaveFocus();
    expect(input).toHaveAccessibleDescription(/Enter a value that matches the required format and range/);

    vi.mocked(changeRuntimeSetting).mockResolvedValueOnce('conflict');
    vi.mocked(listRuntimeSettings).mockResolvedValueOnce({
        available: true,
        fields: { ...fields, 'kb.prompt.timezone': fallback('timezone', 'UTC', { source: 'db', revision: 'concurrent-revision' }) },
    });
    fireEvent.change(input, { target: { value: 'Europe/Paris' } });
    fireEvent.click(save);
    expect(await timeZone.findByRole('alert')).toHaveTextContent('This setting changed.');
    expect(timeZone.getByRole('textbox')).toHaveValue('UTC');
    expect(timeZone.getByRole('textbox')).not.toHaveAttribute('aria-invalid');
    fireEvent.change(timeZone.getByRole('textbox'), { target: { value: 'Europe/Paris' } });
    fireEvent.click(save);
    await waitFor(() => expect(changeRuntimeSetting).toHaveBeenLastCalledWith(
        'kb.prompt.timezone', 'set', 'concurrent-revision', 'Europe/Paris',
    ));
});

it('keeps deployment diagnostics visible without a writable store and exposes only read-only values', async () => {
    mount('it', false);
    const deploy = within(await screen.findByRole('region', { name: 'Gestite dal deploy' }));
    expect(deploy.getByText('Sola lettura')).toBeVisible();
    expect(await deploy.findByText('text-embedding-3-small')).toBeVisible();
    expect(deploy.getByText('Configurato · valore nascosto')).toBeVisible();
    expect(deploy.getByText('Schema PostgreSQL')).toBeVisible();
    expect(deploy.queryByRole('button', { name: /salva|importa|rimuovi/i })).toBeNull();
    expect(deploy.queryByRole('textbox')).toBeNull();
    expect(deploy.getByRole('link', { name: 'Leggi la guida al deploy' })).toHaveAttribute('href', '#guide-managed-deploy');
    expect(screen.getByRole('form', { name: 'Provider predefinito della chat' })).toBeVisible();
    for (const save of screen.getAllByRole('button', { name: 'Salva' })) expect(save).toBeDisabled();
    const help = deploy.getByRole('button', { name: 'Informazioni su Dimensioni dei vettori dei segmenti' });
    help.focus();
    fireEvent.click(help);
    expect(deploy.getByText(/Pianifica un deploy con colonne vettoriali/)).toBeVisible();
    expect(changeRuntimeSetting).not.toHaveBeenCalled();
});

it('opens and focuses a guide section linked by the assistant or by deployment diagnostics', async () => {
    mount('it');
    window.location.hash = '#guide-managed-deploy';
    const heading = await screen.findByRole('heading', { name: 'Verifica le impostazioni del deploy' });
    await waitFor(() => expect(heading.closest('section')).toHaveFocus());
    fireEvent.click(screen.getByRole('button', { name: 'Chiudi la guida' }));
    expect(window.location.hash).toBe('');
    expect(heading).not.toBeInTheDocument();
});

it('provides the operating guide with concrete restore and deployment steps without opening the assistant', async () => {
    mount('it');
    const guide = within(await screen.findByRole('region', { name: 'Come funzionano queste impostazioni' }));
    expect(guide.queryByText('Salva, importa o torna al valore precedente')).toBeNull();
    fireEvent.click(guide.getByRole('button', { name: 'Leggi la guida operativa' }));
    expect(guide.getByRole('heading', { name: 'Salva, importa o torna al valore precedente' })).toBeVisible();
    expect(guide.getByText(/Importa nel DB copia il valore di ambiente/)).toBeVisible();
    expect(guide.getByRole('heading', { name: 'Verifica le impostazioni del deploy' })).toBeVisible();
});
