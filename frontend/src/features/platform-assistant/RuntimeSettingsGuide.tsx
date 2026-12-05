import { useEffect, useState } from 'react';
import { BookOpen, ChevronDown } from 'lucide-react';
import { Button } from '../../components/Button';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardIcon, CardTitle } from '../../components/ui/card';
import { useUiTranslation } from '../../lib/ui-locale';
import { PlatformAssistantButton } from './PlatformAssistant';
import { PLATFORM_GUIDES } from './platform-guides';

const GUIDE_HASH = /^#guide-[a-z-]+$/;

export function RuntimeSettingsGuide() {
    const { locale, t } = useUiTranslation();
    const guide = PLATFORM_GUIDES['runtime-settings'][locale];
    const [open, setOpen] = useState(() => GUIDE_HASH.test(window.location.hash));

    useEffect(() => {
        function revealSource() {
            const hash = window.location.hash;
            if (!GUIDE_HASH.test(hash)) return;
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

    function toggle() {
        if (open && GUIDE_HASH.test(window.location.hash)) {
            const { pathname, search } = window.location;
            window.history.replaceState(window.history.state, '', pathname + search);
        }
        setOpen(!open);
    }

    return <Card variant="settings" role="region" aria-labelledby="runtime-user-guide-title">
        <CardHeader>
            <CardIcon><BookOpen size={19} /></CardIcon>
            <CardTitle><h2 id="runtime-user-guide-title">{t('How these settings work')}</h2></CardTitle>
            <CardDescription>{guide.intro}</CardDescription>
        </CardHeader>
        {open && <CardContent id="runtime-guide-content" className="runtime-guide-topics">
            {guide.sections.map((section) => <section key={section.id} id={`guide-${section.id}`} tabIndex={-1}>
                <h3>{section.title}</h3>
                {section.paragraphs.map((paragraph) => <p key={paragraph}>{paragraph}</p>)}
            </section>)}
        </CardContent>}
        <CardFooter align="end">
            <Button variant="quiet" leadingIcon={<ChevronDown size={16} aria-hidden />}
                aria-expanded={open} aria-controls={open ? 'runtime-guide-content' : undefined} onClick={toggle}>
                {t(open ? 'Close the guide' : 'Read the operating guide')}
            </Button>
            <PlatformAssistantButton />
        </CardFooter>
    </Card>;
}
