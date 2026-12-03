import { MicIcon, SquareIcon } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

import { Button } from '@/components/ui/button';

type Recognition = {
    lang: string;
    interimResults: boolean;
    continuous: boolean;
    onresult:
        | ((e: {
              results: ArrayLike<ArrayLike<{ transcript: string }>>;
          }) => void)
        | null;
    onend: (() => void) | null;
    onerror: ((e: { error: string }) => void) | null;
    start: () => void;
    stop: () => void;
};

/**
 * AI-2: speak instead of typing on pages for clients and visitors, using the browser's own speech recognition (Chrome,
 * Edge, Safari). No audio reaches RightAlly and no credits are used; hidden where the browser has none.
 */
export function SpeakButton({
    onText,
    lang = 'en-US',
    label = 'Speak',
    stopLabel = 'Stop',
    blocked = 'Allow the microphone for this site to speak. You can always type instead.',
}: {
    onText: (text: string) => void;
    lang?: string;
    label?: string;
    stopLabel?: string;
    blocked?: string;
}) {
    const [supported, setSupported] = useState(false);
    const [listening, setListening] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const rec = useRef<Recognition | null>(null);

    useEffect(() => {
        const w = window as unknown as Record<string, unknown>;
        setSupported(!!(w.SpeechRecognition || w.webkitSpeechRecognition));
    }, []);

    if (!supported) {
        return null;
    }

    const start = () => {
        const w = window as unknown as Record<string, new () => Recognition>;
        const Speech = w.SpeechRecognition ?? w.webkitSpeechRecognition;
        const r = new Speech();
        r.lang = lang;
        r.interimResults = false;
        r.continuous = false;
        setError(null);
        r.onresult = (e) => {
            let text = '';
            for (let i = 0; i < e.results.length; i++) {
                text += e.results[i][0].transcript;
            }
            if (text.trim() !== '') {
                onText(text.trim());
            }
        };
        r.onerror = (e) => {
            if (
                e.error === 'not-allowed' ||
                e.error === 'service-not-allowed'
            ) {
                setError(blocked);
            }
        };
        r.onend = () => {
            setListening(false);
            rec.current = null;
        };
        rec.current = r;
        try {
            r.start();
            setListening(true);
        } catch {
            setListening(false);
        }
    };

    return (
        <span className="inline-flex flex-col gap-1">
            <Button
                type="button"
                variant={listening ? 'destructive' : 'outline'}
                aria-label={listening ? stopLabel : label}
                onClick={() => (listening ? rec.current?.stop() : start())}
            >
                {listening ? (
                    <SquareIcon aria-hidden="true" />
                ) : (
                    <MicIcon aria-hidden="true" />
                )}
                {listening ? stopLabel : label}
            </Button>
            {error && (
                <span role="alert" className="text-xs text-destructive">
                    {error}
                </span>
            )}
        </span>
    );
}
