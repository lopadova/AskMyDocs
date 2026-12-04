import { afterEach, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { setLocalUiLocale } from '../../../lib/ui-locale';
import { RuntimeSettingsView } from './RuntimeSettingsView';
import { changeRuntimeSetting, listRuntimeSettings, type RuntimeSetting } from './runtime-settings.api';

vi.mock('./runtime-settings.api', () => ({
    listRuntimeSettings: vi.fn(),
    changeRuntimeSetting: vi.fn(),
}));

const credential: RuntimeSetting = { type: 'secret', source: 'db', fallback_source: 'env', revision: 'mock-revision', can_import: true };
const enabled: RuntimeSetting = { type: 'bool', source: 'default', fallback_source: 'default', revision: null, can_import: false, value: true, fallback: true };

afterEach(() => {
    vi.resetAllMocks();
    localStorage.clear();
});

function mount(locale: 'it' | 'en') {
    setLocalUiLocale(locale);
    vi.mocked(listRuntimeSettings).mockResolvedValue({
        available: true, fields: { 'ai.providers.openai.key': credential, 'kb.embedding_cache.enabled': enabled },
    });
    vi.mocked(changeRuntimeSetting).mockResolvedValue('ok');
    return render(<QueryClientProvider client={new QueryClient()}><RuntimeSettingsView /></QueryClientProvider>);
}

it('shows only credential provenance and requires explicit confirmation to import over an override', async () => {
    mount('en');
    const card = within(await screen.findByRole('region', { name: 'OpenAI' }));
    expect(card.getByLabelText('API key')).toHaveValue('');
    expect(card.getByText('Database override')).toBeVisible();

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
    expect(card.getByLabelText('API key')).toHaveValue('');
});

it('renders Italian copy, exposes native focusable field help and saves false', async () => {
    mount('it');
    expect(await screen.findByRole('heading', { name: 'Impostazioni runtime della piattaforma' })).toBeVisible();
    const card = within(await screen.findByRole('region', { name: 'Cache degli embedding' }));
    const help = card.getByRole('button', { name: 'Informazioni su Riusa gli embedding' });
    help.focus();
    expect(help).toHaveFocus();
    fireEvent.click(help);
    expect(help).toHaveAttribute('aria-expanded', 'true');
    expect(card.getByText(/Si applica a richieste e job/)).toBeVisible();
    fireEvent.keyDown(help, { key: 'Escape' });
    expect(help).toHaveAttribute('aria-expanded', 'false');

    fireEvent.change(card.getByRole('combobox', { name: 'Riusa gli embedding' }), { target: { value: 'false' } });
    fireEvent.click(card.getByRole('button', { name: 'Salva' }));
    await waitFor(() => expect(changeRuntimeSetting).toHaveBeenCalledWith('kb.embedding_cache.enabled', 'set', null, false));
    expect(await card.findByRole('status')).toHaveTextContent('Impostazione salvata.');
});
