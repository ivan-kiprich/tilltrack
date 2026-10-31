import { Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import { create } from '@/routes/sales';

export default function SalesCreate() {
    return (
        <>
            <Head title="New Sale" />

            <div className="space-y-6 p-4">
                <Heading title="New Sale" description="Coming soon" />
            </div>
        </>
    );
}

SalesCreate.layout = {
    breadcrumbs: [
        {
            title: 'New Sale',
            href: create(),
        },
    ],
};
