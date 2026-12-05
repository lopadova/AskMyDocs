import { useEffect, useState } from 'react';
import { BookOpen, ChevronDown } from 'lucide-react';
import { Button } from '../../components/Button';
import { useUiTranslation } from '../../lib/ui-locale';
import { PlatformAssistantButton } from './PlatformAssistant';
import { PLATFORM_GUIDES } from './platform-guides';

export function RuntimeSettingsGuide() {
    const { locale, t } = useUiTranslation();
    const guide = PLATFORM_GUIDES['runtime-settings'][locale];
    const [open, setOpen] = useState(() => window.location.hash.startsWith('#guide-'));

    useEffect(() => {
        function revealSource() {
            const hash = window.location.hash;
            if (!/^#guide-[a-z-]+$/.test(hash)) return;
            setOpen(true);
            requestAnimationFrame(() => {
                const topic = document.getElementById(hash.slice(1));
                topic?.focus({ preventScroll: true });
                topic?.scrollIntoView();
            });
        }
        revealSource();
        window.addEventListener('hashchange', revealSource);
        return () => window.removeEventListener('hashchange', revealSource);
    }, []);

    return <section className="runtime-card runtime-user-guide" aria-labelledby="runtime-user-guide-title">
        <header className="runtime-card-heading">
            <span className="runtime-card-icon"><BookOpen size={19} aria-hidden /></span>
            <div>
                <h2 id="runtime-user-guide-title">{t('How these settings work')}</h2>
                <p>{guide.intro}</p>
            </div>
        </header>
        <div className="runtime-guide-actions">
            <ButtonGuideToggle open={open} toggle={() => setOpen(!open)} />
            <PlatformAssistantButton />
        </div>
        {open && <div id="runtime-guide-content" className="runtime-guide-topics">
            {guide.sections.map((section) => <section key={section.id} id={`guide-${section.id}`} tabIndex={-1}>
                <h3>{section.title}</h3>
                {section.paragraphs.map((paragraph) => <p key={paragraph}>{paragraph}</p>)}
            </section>)}
        </div>}
    </section>;
}

function ButtonGuideToggle({ open, toggle }: { open: boolean; toggle: () => void }) {
    const { t } = useUiTranslation();
    return <Button variant="quiet" size="sm" leadingIcon={<ChevronDown size={16} aria-hidden />}
        aria-expanded={open} aria-controls={open ? 'runtime-guide-content' : undefined} onClick={toggle}>
        {t(open ? 'Close the guide' : 'Read the operating guide')}
    </Button>;
}
