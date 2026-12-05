import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { ButtonSystemDemo } from './ButtonSystemDemo';

describe('ButtonSystemDemo', () => {
    it('documents every action hierarchy and interaction state', () => {
        render(<ButtonSystemDemo />);

        expect(screen.getByRole('heading', { name: 'Application chrome' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Notifications demo' })).toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'Core foundations' })).toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'Feedback & alerts' })).toBeInTheDocument();
        expect(screen.getByText('Request not completed')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Primary action' })).toHaveAttribute('data-variant', 'primary');
        expect(screen.getByRole('button', { name: 'Secondary action' })).toHaveAttribute('data-variant', 'secondary');
        expect(screen.getByRole('button', { name: 'Quiet action' })).toHaveAttribute('data-variant', 'quiet');
        expect(screen.getByRole('button', { name: 'Destructive action' })).toHaveAttribute('data-variant', 'danger');
        expect(screen.getByText('Keyboard focus')).toBeInTheDocument();
        expect(screen.getByText('Working')).toBeInTheDocument();
    });

    it('demonstrates accessible exclusive button groups', () => {
        render(<ButtonSystemDemo />);

        const overview = screen.getByRole('button', { name: 'Overview' });
        const details = screen.getByRole('button', { name: 'Details' });
        expect(overview).toHaveAttribute('aria-pressed', 'true');
        expect(details).toHaveAttribute('aria-pressed', 'false');

        fireEvent.click(details);

        expect(overview).toHaveAttribute('aria-pressed', 'false');
        expect(details).toHaveAttribute('aria-pressed', 'true');
    });

    it('demonstrates inline validation, saving and restoring a local settings example', () => {
        render(<ButtonSystemDemo />);

        const cards = within(screen.getByRole('region', { name: 'Cards and forms' }));
        const form = within(cards.getByRole('form', { name: 'Default chat' }));
        const model = form.getByRole('textbox', { name: 'Default text model' });
        const save = form.getByRole('button', { name: 'Save example' });
        expect(save).toHaveAttribute('data-variant', 'primary');
        expect(model).toBeRequired();
        expect(model).toHaveAccessibleDescription('Enter a model identifier, for example openai/gpt-4o-mini.');

        fireEvent.change(model, { target: { value: '  ' } });
        fireEvent.click(save);
        expect(model).toHaveFocus();
        expect(model).toBeInvalid();
        expect(model).toHaveValue('  ');
        expect(model).toHaveAccessibleDescription(/Enter a model identifier before saving/);
        expect(form.getByRole('alert')).toHaveTextContent('Enter a model identifier before saving.');

        fireEvent.change(model, { target: { value: 'example/model' } });
        expect(form.getByText('openai/gpt-4o-mini')).toBeInTheDocument();
        fireEvent.click(save);
        expect(model).toBeValid();
        expect(form.getByText('Database override')).toBeInTheDocument();
        expect(form.getByRole('status')).toHaveTextContent('The effective value has been updated.');

        fireEvent.change(model, { target: { value: 'another-model' } });
        fireEvent.click(form.getByRole('button', { name: 'Discard changes' }));
        expect(model).toHaveValue('example/model');

        const options = form.getByRole('button', { name: 'Example options' });
        fireEvent.click(options);
        const popover = within(screen.getByRole('dialog', { name: 'Example options' }));
        fireEvent.click(popover.getByRole('button', { name: 'Reset example' }));
        expect(model).toHaveValue('openai/gpt-4o-mini');
        expect(form.getByText('Environment')).toBeInTheDocument();

        const deployment = within(cards.getByRole('region', { name: 'Managed by deployment' }));
        expect(deployment.getByText('Read only')).toBeInTheDocument();
        const guidance = deployment.getByRole('button', { name: 'Show guidance' });
        expect(guidance).toHaveAttribute('aria-expanded', 'false');
        fireEvent.click(guidance);
        expect(deployment.getByText('Review model and dimensions together before rebuilding the index.')).toBeVisible();
        expect(guidance).toHaveAttribute('aria-expanded', 'true');
        expect(save.closest('[data-slot="card-footer"]')).toHaveAttribute('data-align', 'spread');
        expect(guidance.closest('[data-slot="card-footer"]')).toHaveAttribute('data-align', 'end');
        expect(cards.getByLabelText('API key')).toHaveValue('');
        expect(cards.getByRole('button', { name: 'Saving changes' })).toBeDisabled();
    });
});
