import { describe, expect, it } from 'vitest';
import { downloadName, fileType } from './fileName';

describe('fileType', () => {
  it('takes the type of the file, not a dot in its name', () => {
    expect(fileType('Инструкция 1.2 OptiBond', 'pdf')).toBe('PDF');
    expect(fileType('Инструкция', 'xlsx')).toBe('XLSX');
  });

  it('reads the name when the type is not known', () => {
    expect(fileType('price.docx')).toBe('DOCX');
    expect(fileType('README')).toBe('FILE');
    expect(fileType('README', null)).toBe('FILE');
  });
});

describe('downloadName', () => {
  it('adds the extension a renamed file lost, once', () => {
    expect(downloadName('Врач у кресла', 'jpg')).toBe('Врач у кресла.jpg');
    expect(downloadName('slide.JPG', 'jpg')).toBe('slide.JPG');
    expect(downloadName('slide', null)).toBe('slide');
  });
});
