import * as Popover from '@radix-ui/react-popover';

export default function Help({ label, children }) {
    return (
        <Popover.Root>
            <Popover.Trigger type="button" className="pref-help" aria-label={`Ajuda sobre ${label}`}>?</Popover.Trigger>
            <Popover.Portal>
                <Popover.Content className="pref-tip" aria-label={label} side="top" sideOffset={6} collisionPadding={12}>
                    {children}
                    <Popover.Arrow />
                </Popover.Content>
            </Popover.Portal>
        </Popover.Root>
    );
}
