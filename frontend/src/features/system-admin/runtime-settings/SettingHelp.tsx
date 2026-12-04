import { useId, useState, type ReactNode } from 'react';
import { Info } from 'lucide-react';
import { Button } from '../../../components/Button';

export function SettingHelp({ label, children }: { label: string; children: ReactNode }) {
    const id = useId();
    const [hovered, setHovered] = useState(false);
    const [expanded, setExpanded] = useState(false);
    const open = expanded || hovered;
    return <div className="runtime-info"
        onPointerEnter={(event) => { if (event.pointerType === 'mouse') setHovered(true); }}
        onPointerLeave={() => setHovered(false)}
        onBlur={(event) => { if (!event.currentTarget.contains(event.relatedTarget)) setExpanded(false); }}
        onKeyDown={(event) => {
            if (event.key === 'Escape') { setExpanded(false); setHovered(false); }
        }}>
        <Button size="sm" variant="quiet" iconOnly aria-label={label} aria-controls={id} aria-expanded={open}
            onClick={() => { setExpanded(!expanded); setHovered(false); }}>
            <Info size={16} aria-hidden />
        </Button>
        <div className="runtime-info-panel" id={id} hidden={!open}>{children}</div>
    </div>;
}
