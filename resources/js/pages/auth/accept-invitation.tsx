import { Head, useForm } from '@inertiajs/react';

import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';

type Props = {
    token: string;
    email: string;
    firstName: string;
    lastName: string;
    tenantName: string;
    kind: string;
    signedInAs: string | null;
};

export default function AcceptInvitation(props: Props) {
    const form = useForm({
        first_name: props.firstName,
        last_name: props.lastName,
        password: '',
        password_confirmation: '',
    });

    return (
        <>
            <Head title="Accept invitation" />
            <dl className="mb-6 grid gap-1.5 rounded-xl border border-[#E3E8F2] bg-[#F7F9FD] p-4 text-sm dark:border-border dark:bg-muted/40">
                <div className="flex justify-between gap-4">
                    <dt className="text-muted-foreground">Joining</dt>
                    <dd className="text-right font-semibold">
                        {props.tenantName}
                    </dd>
                </div>
                <div className="flex justify-between gap-4">
                    <dt className="text-muted-foreground">Role</dt>
                    <dd className="text-right font-semibold">{props.kind}</dd>
                </div>
                <div className="flex justify-between gap-4">
                    <dt className="text-muted-foreground">Sign-in email</dt>
                    <dd className="truncate text-right font-semibold">
                        {props.email}
                    </dd>
                </div>
            </dl>
            {props.signedInAs && (
                <p
                    role="status"
                    className="mb-6 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950"
                >
                    {props.signedInAs} is signed in on this browser. When you
                    accept, {props.signedInAs} is signed out and your own
                    account opens.
                </p>
            )}
            <form
                className="flex flex-col gap-6"
                noValidate
                onSubmit={(event) => {
                    event.preventDefault();
                    form.post(`/invitations/${props.token}`);
                }}
            >
                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="grid gap-2">
                        <Label htmlFor="first_name">First name</Label>
                        <Input
                            id="first_name"
                            required
                            autoComplete="given-name"
                            value={form.data.first_name}
                            onChange={(e) =>
                                form.setData('first_name', e.target.value)
                            }
                        />
                        <InputError message={form.errors.first_name} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="last_name">Last name</Label>
                        <Input
                            id="last_name"
                            required
                            autoComplete="family-name"
                            value={form.data.last_name}
                            onChange={(e) =>
                                form.setData('last_name', e.target.value)
                            }
                        />
                        <InputError message={form.errors.last_name} />
                    </div>
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="password">Create a password</Label>
                    <PasswordInput
                        id="password"
                        required
                        autoComplete="new-password"
                        value={form.data.password}
                        onChange={(e) =>
                            form.setData('password', e.target.value)
                        }
                    />
                    <p className="text-xs text-muted-foreground">
                        At least 8 characters.
                    </p>
                    <InputError message={form.errors.password} />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="password_confirmation">
                        Confirm password
                    </Label>
                    <PasswordInput
                        id="password_confirmation"
                        required
                        autoComplete="new-password"
                        value={form.data.password_confirmation}
                        onChange={(e) =>
                            form.setData(
                                'password_confirmation',
                                e.target.value,
                            )
                        }
                    />
                </div>
                <Button type="submit" disabled={form.processing}>
                    {form.processing && <Spinner />}
                    Join {props.tenantName}
                </Button>
            </form>
        </>
    );
}

AcceptInvitation.layout = {
    title: 'Welcome to RightAlly',
    description: 'Choose a password and you are in.',
};
