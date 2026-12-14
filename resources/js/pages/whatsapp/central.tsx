import { Head } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import './central.css';

export default function WhatsAppCentral() {
    const content = useRef<HTMLDivElement>(null);

    useEffect(() => {
        const host = content.current;
        const template = document.getElementById('whatsapp-content');
        if (host && template instanceof HTMLTemplateElement) {
            host.replaceChildren(template.content.cloneNode(true));
        }
    }, []);

    return (
        <>
            <Head title="WhatsApp" />
            <div ref={content} className="whatsapp-central" />
        </>
    );
}
