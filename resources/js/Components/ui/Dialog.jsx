import { useEffect } from 'react';

/**
 * Diálogo centralizado: clique fora ou Esc fecha (onClose ausente =
 * não fecha, ex. enviando). `as="form"` + onSubmit pra diálogo-formulário.
 */
export default function Dialog({ title, onClose, as: Tag = 'div', className = '', style, children, ...props }) {
    useEffect(() => {
        if (!onClose) return undefined;
        const onKey = (e) => e.key === 'Escape' && onClose();
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [onClose]);

    return (
        <div className="dialog-backdrop" onClick={onClose}>
            <Tag className={`dialog ${className}`.trim()} style={style} onClick={(e) => e.stopPropagation()} {...props}>
                {title && <h3 className="dialog-title">{title}</h3>}
                {children}
            </Tag>
        </div>
    );
}
