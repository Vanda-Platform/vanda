import { useId, useState, type FormEvent } from 'react';
import { Dialog, Heading, Modal, ModalOverlay } from 'react-aria-components';
import { useCopy } from '../copy';
import { t } from '../i18n';
import { useStore } from '../store';
import { saveFile, type FileDetails, type UploadResult } from '../transport';
import { buttonClass, controlClass, cx, Icon, invalidClass, Spinner } from '../ui';

const text = (value?: string | null) => value ?? '';

/**
 * "File details" of an Upload field with ->details(): the name people see, the alternative text of a
 * picture, a description and the link. Saved at once on the attachment, apart from the page's form.
 */
export function FileDetailsDialog({ path, file, onSaved, onClose }: { path: string; file: UploadResult; onSaved: (file: UploadResult) => void; onClose: () => void }) {
  const id = useId();
  const store = useStore();
  const { copied, copy } = useCopy();
  const before: FileDetails = { name: file.name, alt: text(file.alt), description: text(file.description) };
  const [details, setDetails] = useState(before);
  const [errors, setErrors] = useState<Partial<Record<keyof FileDetails, string[]>>>({});
  const [failed, setFailed] = useState(false);
  const [saving, setSaving] = useState(false);
  const changed = (Object.keys(before) as (keyof FileDetails)[]).some((key) => details[key] !== before[key]);
  const picture = file.mime.startsWith('image/');

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    // The field may stand in a modal: React carries this submit up to the modal's own form.
    event.stopPropagation();
    if (saving) return;
    if (!changed) return onClose();

    setSaving(true);
    setFailed(false);
    try {
      const { status, data } = await saveFile(store.get().page, path, file.value, details);
      if (status === 422) {
        setErrors(data.errors ?? {});
        setSaving(false);
        return;
      }
      onSaved(data);
      store.notify(t('fileSaved'));
      onClose();
    } catch {
      setFailed(true);
      setSaving(false);
    }
  };

  const control = (key: keyof FileDetails) => ({
    id: `${id}-${key}`,
    value: details[key],
    onChange: (event: { target: { value: string } }) => setDetails({ ...details, [key]: event.target.value }),
    'aria-invalid': errors[key] ? true : undefined,
    'aria-describedby': errors[key] ? `${id}-${key}-error` : undefined,
  });

  const row = (key: keyof FileDetails, label: string, input: React.ReactNode, required = false) => (
    <div className="flex flex-col gap-1.5">
      <label htmlFor={`${id}-${key}`} className="flex items-center gap-1 text-[13px] font-medium text-fg">
        {label}
        {required && (
          <span className="text-danger-fg" aria-hidden="true">
            *
          </span>
        )}
      </label>
      {input}
      {errors[key]?.[0] && (
        <span id={`${id}-${key}-error`} className="flex items-center gap-1.5 text-[12.5px] text-danger-fg">
          <Icon name="alert" className="size-3.5" />
          {errors[key][0]}
        </span>
      )}
    </div>
  );

  return (
    <ModalOverlay
      isOpen
      // A click beside the window must not throw away what was typed; Esc and «Отмена» still close it.
      isDismissable={!changed && !saving}
      onOpenChange={(open) => !open && onClose()}
      className="fixed inset-0 z-50 grid overflow-y-auto bg-(--v-scrim) max-md:items-end md:place-items-center md:p-4"
    >
      <Modal className="w-full border border-line bg-surface shadow-pop outline-none max-md:max-h-[92dvh] max-md:overflow-y-auto max-md:overscroll-contain max-md:rounded-t-2xl max-md:border-b-0 max-md:data-[entering]:animate-[vanda-sheet-in_220ms_cubic-bezier(0.2,0.8,0.2,1)] max-md:motion-reduce:animate-none md:max-w-[440px] md:rounded-xl">
        <Dialog className="flex flex-col outline-none">
          <form noValidate onSubmit={(event) => void submit(event)}>
            <div className="flex items-start justify-between gap-3 px-5 pt-[18px] pb-1">
              <Heading slot="title" className="text-[16px] font-semibold">
                {t('fileDetails')}
              </Heading>
              <button type="button" onClick={onClose} aria-label={t('close')} className="grid size-7 place-items-center rounded-md text-fg-3 hover:bg-surface-2 hover:text-fg">
                <Icon name="x" />
              </button>
            </div>
            <div className="flex flex-col gap-3.5 px-5 py-4">
              {row('name', t('fileName'), <input {...control('name')} type="text" maxLength={255} autoFocus aria-required="true" className={cx(controlClass, errors.name && invalidClass)} />, true)}
              {picture && row('alt', t('fileAlt'), <input {...control('alt')} type="text" maxLength={255} className={cx(controlClass, errors.alt && invalidClass)} />)}
              {row(
                'description',
                t('fileDescription'),
                <textarea {...control('description')} rows={3} maxLength={2000} className={cx(controlClass, 'h-auto resize-y py-2 leading-relaxed', errors.description && invalidClass)} />,
              )}
              {file.url && (
                <div className="flex flex-wrap gap-2">
                  <button type="button" className={buttonClass('secondary', 'sm')} onClick={() => void copy(new URL(file.url!, window.location.href).href)}>
                    <Icon name={copied ? 'check' : 'copy'} />
                    <span aria-live="polite">{copied ? t('linkCopied') : t('copyLink')}</span>
                  </button>
                  <a className={buttonClass('ghost', 'sm')} href={file.url} target="_blank" rel="noreferrer">
                    <Icon name="external" />
                    {t('openInTab')}
                  </a>
                </div>
              )}
              {failed && (
                <span role="alert" className="text-[12.5px] text-danger-fg">
                  {t('requestFailed')}
                </span>
              )}
            </div>
            <div className="flex justify-end gap-2 border-t border-line bg-surface px-5 pt-3 pb-4 md:rounded-b-xl max-md:sticky max-md:bottom-0 max-md:pb-[calc(16px+env(safe-area-inset-bottom))]">
              <button type="button" onClick={onClose} className={buttonClass('secondary')}>
                {t('cancel')}
              </button>
              <button type="submit" disabled={saving} className={buttonClass('primary')}>
                {saving && <Spinner />}
                {t('fileSave')}
              </button>
            </div>
          </form>
        </Dialog>
      </Modal>
    </ModalOverlay>
  );
}
