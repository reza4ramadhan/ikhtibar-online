<?php

namespace Database\Seeders;

use App\Enums\ExamStatus;
use App\Enums\QuestionType;
use App\Enums\SubmitType;
use App\Enums\UserRole;
use App\Models\Cohort;
use App\Models\Exam;
use App\Models\Question;
use App\Models\Subject;
use App\Models\User;
use App\Services\ExamLifecycle;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Data contoh untuk pengembangan lokal SAJA (jangan dijalankan di produksi):
 * `php artisan db:seed --class=DemoSeeder`. Kode ujian: DEMO23.
 */
class DemoSeeder extends Seeder
{
    public const DEMO_MFA_SECRET = 'JBSWY3DPEHPK3PXP';

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('DemoSeeder tidak boleh dijalankan di produksi.');

            return;
        }

        $teacher = new User(['name' => 'Ustadz Demo', 'email' => 'guru@demo.test', 'password' => Hash::make('password-demo-123')]);
        $teacher->role = UserRole::Pengajar;
        $teacher->save();
        // Secret MFA tetap HANYA untuk demo lokal, supaya bisa login tanpa memindai QR.
        $teacher->saveAppAuthenticationSecret(self::DEMO_MFA_SECRET);

        $cohort = new Cohort(['name' => 'Kelas 12-A', 'academic_year' => '2026-2027']);
        $cohort->created_by = $teacher->id;
        $cohort->save();
        foreach (['Abdullah', 'Ahmad', 'Bilal', 'Dawud', 'Faruq', 'Hasan'] as $i => $name) {
            $cohort->students()->create(['roll_number' => $i + 1, 'name' => $name]);
        }

        $subject = Subject::create(['code' => 'FQH', 'name' => 'Fiqih Ibadah']);

        $exam = new Exam([
            'title' => 'Fiqih Ibadah — UTS',
            'subject_id' => $subject->id,
            'cohort_id' => $cohort->id,
            'duration_minutes' => 30,
            'shuffle_questions' => true,
            'shuffle_options' => true,
        ]);
        $exam->created_by = $teacher->id;
        $exam->access_token = 'DEMO23';
        $exam->save();

        $this->question($exam, $teacher, QuestionType::Info, "Bacalah setiap soal dengan teliti.\nPilih satu jawaban yang paling tepat.", []);
        $this->question($exam, $teacher, QuestionType::Mcq, "لا صلاة لمن لم يقرأ بفاتحة الكتاب\nBerdasarkan hadits di atas, apa hukum membaca Al-Fatihah dalam shalat menurut jumhur ulama?", [
            'Sunnah muakkadah' => false, 'Rukun shalat' => true, 'Wajib hanya bagi imam' => false, 'Makruh bagi makmum' => false,
        ], 2);
        $this->question($exam, $teacher, QuestionType::Mcq, "وَمَا خَلَقْتُ الْجِنَّ وَالْإِنْسَ إِلَّا لِيَعْبُدُونِ\nAyat di atas menjadi dalil utama untuk jenis tauhid…", [
            'Rububiyah' => false, 'Uluhiyah' => true, 'Asma wa sifat' => false, 'Semua benar' => false,
        ]);
        $this->question($exam, $teacher, QuestionType::TrueFalse, 'Wudhu batal karena tertidur nyenyak dalam posisi berbaring.', [
            'Benar' => true, 'Salah' => false,
        ]);

        $exam->status = ExamStatus::Ready;
        $exam->save();

        // Draf seperti prototype G-04–G-06: 3 soal lengkap, soal ke-4 belum ada teks dan kunci.
        $draft = new Exam([
            'title' => 'Aqidah I — UTS',
            'subject_id' => Subject::create(['code' => 'AQD', 'name' => 'Aqidah I'])->id,
            'cohort_id' => $cohort->id,
            'duration_minutes' => 90,
        ]);
        $draft->created_by = $teacher->id;
        $draft->save();
        $this->question($draft, $teacher, QuestionType::Info, 'Petunjuk umum: pilih satu jawaban yang paling tepat.', []);
        $this->question($draft, $teacher, QuestionType::Mcq, 'Makna tauhid rububiyah adalah…', [
            'Mengesakan Allah dalam perbuatan-Nya' => true, 'Mengesakan Allah dalam ibadah' => false, 'Menetapkan nama dan sifat Allah' => false,
        ], 5);
        $this->question($draft, $teacher, QuestionType::Mcq, "وَمَا خَلَقْتُ الْجِنَّ وَالْإِنْسَ إِلَّا لِيَعْبُدُونِ\nAyat di atas menjadi dalil utama untuk jenis tauhid…", [
            'Menyembah selain Allah' => false, 'Mengesakan Allah dalam ibadah' => true, 'Mengimani takdir' => false, 'Menetapkan nama dan sifat Allah' => false,
        ], 5);
        $this->question($draft, $teacher, QuestionType::TrueFalse, 'Syirik kecil mengeluarkan pelakunya dari Islam.', ['Benar' => false, 'Salah' => true], 5);
        $this->question($draft, $teacher, QuestionType::Mcq, '', ['' => false, ' ' => false], 5);

        $this->closedExamWithResults($teacher, $cohort);

        $this->command?->info('Demo siap. Siswa: /masuk, kode DEMO23. Guru: /guru, guru@demo.test / password-demo-123,');
        $this->command?->info('kode MFA: php artisan tinker --execute="echo (new PragmaRX\\Google2FA\\Google2FA)->getCurrentOtp(\''.self::DEMO_MFA_SECRET.'\');"');
    }

    /** @param  array<string, bool>  $options */
    private function question(Exam $exam, User $author, QuestionType $type, string $body, array $options, float $points = 1): Question
    {
        $q = new Question(['type' => $type, 'body' => $body, 'points' => $points, 'sort_order' => $exam->questions()->count()]);
        $q->exam()->associate($exam);
        $q->created_by = $author->id;
        $q->save();

        $i = 0;
        foreach ($options as $text => $correct) {
            $o = $q->options()->make(['body' => $text, 'sort_order' => $i++]);
            $o->is_correct = $correct;
            $o->save();
        }

        return $q;
    }

    /** Ujian "Hadits — UTS" yang sudah selesai (G-10), dijalankan lewat ExamLifecycle sungguhan. */
    private function closedExamWithResults(User $teacher, Cohort $cohort): void
    {
        $exam = new Exam([
            'title' => 'Hadits — UTS',
            'subject_id' => Subject::create(['code' => 'HDT', 'name' => 'Hadits'])->id,
            'cohort_id' => $cohort->id,
            'duration_minutes' => 60,
            'result_visibility' => 'score',
        ]);
        $exam->created_by = $teacher->id;
        $exam->save();

        $questions = [
            $this->question($exam, $teacher, QuestionType::Mcq, 'Hadits yang diriwayatkan oleh Bukhari dan Muslim disebut…', [
                'Muttafaq ‘alaih' => true, 'Hadits ahad' => false, 'Hadits mursal' => false, 'Hadits qudsi' => false,
            ], 2),
            $this->question($exam, $teacher, QuestionType::Mcq, "إِنَّمَا الْأَعْمَالُ بِالنِّيَّاتِ\nHadits di atas diriwayatkan oleh sahabat…", [
                'Umar bin Khattab' => true, 'Abu Hurairah' => false, 'Aisyah' => false, 'Anas bin Malik' => false,
            ], 2),
            $this->question($exam, $teacher, QuestionType::TrueFalse, 'Hadits dha‘if boleh dijadikan dasar hukum aqidah.', ['Benar' => false, 'Salah' => true], 1),
        ];
        $exam->status = ExamStatus::Ready;
        $exam->save();

        $lifecycle = app(ExamLifecycle::class);
        // Pola jawaban: indeks opsi per soal (null = tidak dijawab). Siswa ke-6 tidak hadir.
        $patterns = [[0, 0, 1], [0, 1, 1], [0, 0, 0], [1, null, 1], [0, 0, 1]];
        $sessions = [];
        foreach ($cohort->students()->orderBy('roll_number')->take(count($patterns))->get() as $i => $student) {
            [$sessions[$i]] = $lifecycle->join($exam, $student);
        }
        $lifecycle->start($exam);
        foreach ($sessions as $i => $session) {
            $session->refresh();
            foreach ($questions as $qi => $q) {
                if (($choice = $patterns[$i][$qi]) === null) {
                    continue;
                }
                $answer = $session->answers()->make(['question_option_id' => $q->options()->orderBy('sort_order')->get()[$choice]->id]);
                $answer->question()->associate($q);
                $answer->save();
            }
            if ($i < 4) {
                $lifecycle->submit($session->fresh(), SubmitType::Manual);
            }
        }
        $lifecycle->close($exam->fresh()); // siswa ke-5 dikumpulkan paksa
    }
}
