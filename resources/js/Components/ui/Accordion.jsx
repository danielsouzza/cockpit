import * as AccordionPrimitive from '@radix-ui/react-accordion';
import { forwardRef } from 'react';

/**
 * Accordion no padrão ReUI (reui.io/components/accordion — que é o
 * accordion do shadcn em cima do Radix), portado pros tokens Nocturne
 * em vez de Tailwind/shadcn. Estilos em resources/css/app.css (.acc-*).
 *
 * <Accordion type="single" collapsible defaultValue="a" variant="bordered" indicator="plus">
 *   <AccordionItem value="a">
 *     <AccordionTrigger>Título</AccordionTrigger>
 *     <AccordionContent>Conteúdo</AccordionContent>
 *   </AccordionItem>
 * </Accordion>
 *
 * variant:   'default' (linhas com divisor) | 'bordered' (cada item em caixa) | 'ghost' (sem borda, p/ listas/sidebar)
 * indicator: 'chevron' (gira 180°) | 'arrow' (gira 90°, ▸ à esquerda) | 'plus' (+ → −) | 'none'
 */
const cx = (...c) => c.filter(Boolean).join(' ');

export const Accordion = forwardRef(function Accordion({ className, variant = 'default', indicator = 'chevron', ...props }, ref) {
    return (
        <AccordionPrimitive.Root
            ref={ref}
            data-variant={variant}
            data-indicator={indicator}
            className={cx('acc', className)}
            {...props}
        />
    );
});

export const AccordionItem = forwardRef(function AccordionItem({ className, ...props }, ref) {
    return <AccordionPrimitive.Item ref={ref} className={cx('acc-item', className)} {...props} />;
});

const Chevron = () => (
    <svg className="acc-icon acc-icon-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
        <path d="M6 9l6 6 6-6" />
    </svg>
);

const Arrow = () => (
    <svg className="acc-icon acc-icon-arrow" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
        <path d="M9 6l6 6-6 6" />
    </svg>
);

const Plus = () => (
    <svg className="acc-icon acc-icon-plus" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" aria-hidden="true">
        <path d="M5 12h14" />
        <path className="acc-plus-v" d="M12 5v14" />
    </svg>
);

/**
 * `actions`: nós à direita do trigger que NÃO abrem/fecham (ex.: botão
 * "+" de um espaço) — ficam fora do <button> pra não aninhar botões.
 */
export const AccordionTrigger = forwardRef(function AccordionTrigger({ className, children, actions, ...props }, ref) {
    return (
        <AccordionPrimitive.Header className="acc-header">
            <AccordionPrimitive.Trigger ref={ref} className={cx('acc-trigger', className)} {...props}>
                <Arrow />
                <span className="acc-trigger-label">{children}</span>
                <Chevron />
                <Plus />
            </AccordionPrimitive.Trigger>
            {actions && <span className="acc-actions">{actions}</span>}
        </AccordionPrimitive.Header>
    );
});

export const AccordionContent = forwardRef(function AccordionContent({ className, children, ...props }, ref) {
    return (
        <AccordionPrimitive.Content ref={ref} className="acc-content" {...props}>
            <div className={cx('acc-content-inner', className)}>{children}</div>
        </AccordionPrimitive.Content>
    );
});
