import { Link, usePage } from '@inertiajs/react';
import { ShoppingCart } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { create } from '@/routes/sales';

export function MobileNewSaleButton() {
    const { auth } = usePage().props;
    const { isCurrentUrl } = useCurrentUrl();

    if (!auth.user || isCurrentUrl(create())) {
        return null;
    }

    return (
        <div className="fixed inset-x-0 bottom-0 z-30 border-t bg-background/95 p-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))] backdrop-blur md:hidden">
            <Button asChild size="lg" className="h-12 w-full">
                <Link href={create()}>
                    <ShoppingCart />
                    New Sale
                </Link>
            </Button>
        </div>
    );
}
