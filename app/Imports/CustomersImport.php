<?php

namespace App\Imports;

use App\Models\Customer;
use Maatwebsite\Excel\Concerns\ToModel;
use Maatwebsite\Excel\Concerns\WithBatchInserts;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithValidation;

class CustomersImport implements ToModel, WithBatchInserts, WithChunkReading, WithHeadingRow, WithValidation
{
    /** Encabezados en español (plantilla actual) y legacy en indonesio. */
    private function val(array $row, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (isset($row[$key]) && $row[$key] !== '') {
                return $row[$key];
            }
        }

        return null;
    }

    public function model(array $row)
    {
        return new Customer([
            'name' => $this->val($row, 'nombre', 'nama'),
            'no_telp' => $this->val($row, 'telefono', 'telepon'),
            'address' => $this->val($row, 'direccion', 'alamat'),
        ]);
    }

    public function rules(): array
    {
        return [
            'nombre' => ['required_without:nama', 'nullable', 'string', 'max:255'],
            'nama' => ['required_without:nombre', 'nullable', 'string', 'max:255'],
            'telefono' => ['nullable', 'string', 'max:20'],
            'telepon' => ['nullable', 'string', 'max:20'],
        ];
    }

    public function customValidationMessages()
    {
        return [
            'nombre.required_without' => 'El nombre del cliente debe completarse.',
            'nama.required_without' => 'El nombre del cliente debe completarse.',
        ];
    }

    public function batchSize(): int
    {
        return 100;
    }

    public function chunkSize(): int
    {
        return 100;
    }
}
