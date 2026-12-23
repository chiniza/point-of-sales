import type { ReactNode } from 'react';
import { cn } from './cn';

export default function PageHeader({ title, description, actions, className, titleClassName, variant = 'page', children }: { title?: ReactNode; description?: ReactNode; actions?: ReactNode; className?: string; titleClassName?: string; variant?: 'page' | 'hero'; children?: ReactNode }) {
    return (
        <div className={cn(variant === 'hero' ? 'block' : 'flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between', className)}>
            <div className="min-w-0">
                <h1 className={cn(variant === 'hero' ? 'text-4xl font-extrabold text-slate-900 dark:text-white md:text-5xl' : 'text-2xl font-bold text-slate-900 dark:text-white', titleClassName)}>{title}</h1>
                {description ? (
                    <p className="mt-1 text-sm text-slate-500 dark:text-slate-400">{description}</p>
                ) : null}
                {children}
            </div>
            {actions ? <div className="flex shrink-0 flex-wrap items-center gap-2">{actions}</div> : null}
        </div>
    );
}
