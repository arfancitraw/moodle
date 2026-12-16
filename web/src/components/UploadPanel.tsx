import { useState, type ChangeEvent, type DragEvent } from 'react';

interface UploadPanelProps {
  disabled: boolean;
  onUpload: (file: File) => void;
}

export function UploadPanel({ disabled, onUpload }: UploadPanelProps) {
  const [selectedFile, setSelectedFile] = useState<File | null>(null);
  const [clientError, setClientError] = useState<string | null>(null);
  const [dragging, setDragging] = useState(false);

  const acceptFile = (file: File | undefined) => {
    if (!file) {
      return;
    }

    if (!file.name.toLowerCase().endsWith('.csv')) {
      setClientError('Please select a valid .csv file.');
      setSelectedFile(null);
      return;
    }

    setClientError(null);
    setSelectedFile(file);
  };

  const handleFileChange = (event: ChangeEvent<HTMLInputElement>) => {
    acceptFile(event.target.files?.[0]);
  };

  const handleDrop = (event: DragEvent<HTMLDivElement>) => {
    event.preventDefault();
    setDragging(false);
    acceptFile(event.dataTransfer.files[0]);
  };

  return (
    <section
      onDragOver={(e) => {
        e.preventDefault();
        setDragging(true);
      }}
      onDragLeave={() => setDragging(false)}
      onDrop={handleDrop}
      style={{
        border: `2px dashed ${dragging ? '#2563eb' : '#cbd5e1'}`,
        borderRadius: 8,
        padding: '1.25rem',
        backgroundColor: dragging ? '#eff6ff' : '#f8fafc',
        marginBottom: '1rem',
      }}
    >
      <div style={{ display: 'flex', flexWrap: 'wrap', gap: '0.75rem', alignItems: 'center' }}>
        <input
          type="file"
          accept=".csv,text/csv"
          disabled={disabled}
          onChange={handleFileChange}
          aria-label="Choose CSV file"
        />
        <button
          type="button"
          disabled={disabled || selectedFile === null}
          onClick={() => selectedFile && onUpload(selectedFile)}
          style={{
            padding: '0.5rem 1rem',
            borderRadius: 6,
            border: 'none',
            backgroundColor: disabled || !selectedFile ? '#94a3b8' : '#2563eb',
            color: '#fff',
            cursor: disabled || !selectedFile ? 'not-allowed' : 'pointer',
            fontWeight: 600,
          }}
        >
          {disabled ? 'Processing...' : 'Preview Diff'}
        </button>
      </div>
      {selectedFile && (
        <p style={{ margin: '0.5rem 0 0', fontSize: '0.875rem', color: '#475569' }}>
          Selected: <strong>{selectedFile.name}</strong> ({selectedFile.size.toLocaleString()} bytes)
        </p>
      )}
      {clientError && (
        <p role="alert" style={{ margin: '0.5rem 0 0', color: '#b91c1c', fontSize: '0.875rem' }}>
          {clientError}
        </p>
      )}
    </section>
  );
}
