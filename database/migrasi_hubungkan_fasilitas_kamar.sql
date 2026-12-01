-- Opsional: hubungkan fasilitas lama ke kamar berdasarkan teks deskripsi kamar,
-- hanya untuk kamar yang belum punya relasi di fasilitas_kamar.
INSERT INTO fasilitas_kamar (fasilitas_id, kamar_id)
SELECT f.id, k.id
FROM kamar k
JOIN fasilitas f
  ON f.kategori = 'Fasilitas Kamar' AND f.aktif IS TRUE AND f.dihapus_pada IS NULL
WHERE NOT EXISTS (SELECT 1 FROM fasilitas_kamar x WHERE x.kamar_id = k.id)
  AND (
       (f.nama ILIKE '%wi-fi%'       AND k.deskripsi ~* 'wi-?fi')
    OR (f.nama ILIKE '%smart tv%'    AND k.deskripsi ~* 'smart tv')
    OR (f.nama ILIKE '%pemanas%'     AND k.deskripsi ~* 'air panas')
    OR (f.nama ILIKE '%mandi dalam%' AND k.deskripsi ~* 'kamar mandi dalam|km dalam')
    OR (f.nama ILIKE '%pemandangan%' AND k.deskripsi ~* 'pemandangan|pegunungan|gunung')
  )
ON CONFLICT DO NOTHING;
