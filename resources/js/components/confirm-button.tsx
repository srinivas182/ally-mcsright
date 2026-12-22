import { type ReactNode, useState } from 'react';

import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Textarea } from '@/components/ui/textarea';

/**
 * QA 22 Dec (Lakshmi B144, B152): a button that asks first, in the app's own box (not the browser's), and can ask
 * for a reason. The action runs only after "Yes".
 */
export function ConfirmButton({
    children,
    title,
    body,
    yes,
    onConfirm,
    reason,
    size = 'sm',
    variant = 'ghost',
    className,
}: {
    children: ReactNode;
    title: string;
    body?: string;
    yes: string;
    onConfirm: (reason: string) => void;
    /** Ask for a reason: the label of the box. "Yes" stays off until something is typed. */
    reason?: string;
    size?: 'sm' | 'default';
    variant?: 'ghost' | 'outline' | 'destructive' | 'default';
    className?: string;
}) {
    const [open, setOpen] = useState(false);
    const [why, setWhy] = useState('');

    return (
        <>
            <Button
                type="button"
                size={size}
                variant={variant}
                className={className}
                onClick={() => setOpen(true)}
            >
                {children}
            </Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{title}</DialogTitle>
                        {body && <DialogDescription>{body}</DialogDescription>}
                    </DialogHeader>
                    {reason && (
                        <label className="grid gap-1 text-sm">
                            {reason}
                            <Textarea
                                rows={3}
                                value={why}
                                onChange={(e) => setWhy(e.target.value)}
                            />
                        </label>
                    )}
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setOpen(false)}
                        >
                            No, keep it
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            disabled={reason !== undefined && why.trim() === ''}
                            onClick={() => {
                                setOpen(false);
                                onConfirm(why.trim());
                                setWhy('');
                            }}
                        >
                            {yes}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
