/** What the badge of a file without a picture says: the type of the file itself, whatever it is called. */
export function fileType(name: string, extension?: string | null): string {
  const type = extension ?? (name.includes('.') ? name.split('.').pop() : '');
  return type ? type.slice(0, 4).toUpperCase() : 'FILE';
}

/** The name to save a file under: one given in "File details" may have no extension. */
export function downloadName(name: string, extension?: string | null): string {
  return !extension || name.toLowerCase().endsWith(`.${extension.toLowerCase()}`) ? name : `${name}.${extension}`;
}
