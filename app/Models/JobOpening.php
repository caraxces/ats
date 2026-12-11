<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Vị trí tuyển dụng / danh mục JD (bảng `jobs`). Tên lớp tránh nhầm với job của hàng đợi. */
class JobOpening extends Model
{
    use HasUuids;

    protected $table = 'jobs';

    public const EMPLOYMENT_TYPES = ['Full-time', 'Part-time', 'Thực tập', 'Thời vụ'];

    public const POSITION_STATUSES = ['Active', 'Open', 'Closed'];

    public const COUNTRIES = ['VNM', 'USA'];

    /** Thứ tự phòng ban trong danh mục vị trí của HR. */
    public const DEPT_ORDER = ['BOD', 'HRD', 'ACC', 'BUD', 'CSD', 'MKT', 'R&D', 'WHD', 'TSD', 'CON'];

    protected $fillable = [
        'title', 'title_en', 'department', 'dept_code', 'position_no', 'level_code', 'position_code',
        'report_to', 'started_on', 'ended_on', 'country', 'position_status',
        'headcount', 'location', 'employment_type', 'hiring_manager',
        'salary_range', 'target_date', 'is_open', 'jd_summary', 'jd_responsibilities',
        'jd_requirements', 'jd_benefits', 'created_by',
    ];

    protected $attributes = ['headcount' => 1, 'is_open' => true];

    protected function casts(): array
    {
        return [
            'headcount' => 'integer',
            'is_open' => 'boolean',
            'target_date' => 'date:Y-m-d',
            'started_on' => 'date:Y-m-d',
            'ended_on' => 'date:Y-m-d',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (JobOpening $job) {
            $job->syncPositionCatalog();
        });
    }

    /** @return list<array{0:string,1:string,2:string,3:string,4:string,5:string,6:string,7:string,8:string,9:?string,10:string,11:string}> */
    public static function positionCatalogRows(): array
    {
        return [
            ['Giám đốc vận hành', 'Chief of Operation', 'Ban Giám đốc', 'BOD', '00', 'D', 'BOD-JD-00.D', 'BOD', '2026-01-01', null, 'VNM', 'Active'],
            ['Trưởng phòng Nhân sự', 'HR Manager', 'Nhân sự', 'HRD', '01', 'M', 'HRD-JD-01.M', 'COO', '2024-12-01', null, 'VNM', 'Active'],
            ['Trưởng phòng kế toán', 'Accounting Manager', 'Kế toán', 'ACC', '01', 'M', 'ACC-JD-01.M', 'COO', '2025-01-01', null, 'VNM', 'Active'],
            ['Chuyên viên kế toán', 'Accountant', 'Kế toán', 'ACC', '02', 'S', 'ACC-JD-02.S', 'Accounting Manager', '2005-07-01', null, 'VNM', 'Active'],
            ['Quản lý Quỹ', 'Treasury Manager', 'Kế toán', 'ACC', '03', 'M', 'ACC-JD-03.M', 'COO', '2025-01-01', null, 'VNM', 'Active'],
            ['Quản lý kinh doanh ngành hàng', 'Business Unit Manager', 'Ngành hàng', 'BUD', '01', 'M', 'BUD-JD-01.M', 'COO', '2005-07-01', null, 'VNM', 'Active'],
            ['Chuyên viên mua hàng', 'Purchasing Specialist', 'Ngành hàng', 'BUD', '02', 'S-PU', 'BUD-JD-02.S-PU', 'Business Unit Manager', '2005-07-01', null, 'VNM', 'Active'],
            ['Chuyên viên sản phẩm', 'Product Specialist', 'Ngành hàng', 'BUD', '03', 'S-PR', 'BUD-JD-03.S-PR', 'Business Unit Manager', '2005-07-01', null, 'VNM', 'Active'],
            ['Trưởng nhóm thương mại điện tử - bán lẻ', 'Ecommerce Lead - Retail', 'Ngành hàng', 'BUD', '04', 'L-RE', 'BUD-JD-04.L-RE', 'Business Unit Manager', '2024-01-01', null, 'VNM', 'Active'],
            ['Trưởng nhóm thương mại điện tử - sàn', 'Ecommerce Lead - Marketplace', 'Ngành hàng', 'BUD', '05', 'L-MA', 'BUD-JD-05.L-MA', 'Business Unit Manager', '2024-01-01', null, 'VNM', 'Active'],
            ['Chuyên viên thương mại điện tử - sàn', 'Ecommerce Specialist - Marketplace', 'Ngành hàng', 'BUD', '06', 'S-MA', 'BUD-JD-06.S-MA', 'Business Unit Manager', '2024-01-01', null, 'VNM', 'Active'],
            ['Chuyên viên thương mại điện tử - bán sỉ', 'Ecommerce Specialist - Wholesales', 'Ngành hàng', 'BUD', '07', 'S-WH', 'BUD-JD-07.S-WH', 'Business Unit Manager', '2024-04-01', '2025-10-01', 'VNM', 'Closed'],
            ['Chuyên viên thương mại điện tử - bán lẻ', 'Ecommerce Specialist - Retail', 'Ngành hàng', 'BUD', '08', 'S-RE', 'BUD-JD-08.S-RE', 'Business Unit Manager', '2024-01-01', null, 'VNM', 'Active'],
            ['Trưởng phòng chăm sóc khách hàng', 'Customer Service Manager', 'Chăm sóc khách hàng', 'CSD', '01', 'M', 'CSD-JD-01.M', 'CEO', '2024-01-01', null, 'USA', 'Open'],
            ['Chuyên viên chăm sóc khách hàng', 'Customer Service Specialist', 'Chăm sóc khách hàng', 'CSD', '02', 'S', 'CSD-JD-02.S', 'COO/CSM', '2005-07-01', null, 'VNM', 'Active'],
            ['Trưởng phòng tiếp thị', 'Marketing Manager', 'Tiếp thị', 'MKT', '01', 'M', 'MKT-JD-01.M', 'Warehouse Manager', '2024-01-01', null, 'VNM', 'Active'],
            ['Chuyên viên tiếp thị phương tiện truyền thông', 'Social Media Marketing', 'Tiếp thị', 'MKT', '03', 'S-SM', 'MKT-JD-03.S-SM', 'Marketing Manager', '2024-01-01', null, 'VNM', 'Active'],
            ['Chuyên viên tiếp thị thư điện tử', 'Email Marketing', 'Tiếp thị', 'MKT', '04', 'S-EM', 'MKT-JD-04.S-EM', 'Marketing Manager', '2024-01-01', null, 'VNM', 'Active'],
            ['Chuyên viên tiếp thị hiệu suất', 'Performance Marketing', 'Tiếp thị', 'MKT', '05', 'S-PE', 'MKT-JD-05.S-PE', 'Marketing Manager', '2024-01-01', null, 'VNM', 'Active'],
            ['Chuyên viên thiết kế đồ họa', 'Graphic Designer', 'Tiếp thị', 'MKT', '06', 'S-DE', 'MKT-JD-06.S-DE', 'Marketing Manager', '2024-01-01', null, 'VNM', 'Active'],
            ['Chuyên viên sản xuất video, hình ảnh', 'Video', 'Tiếp thị', 'MKT', '07', 'S-VD', 'MKT-JD-07.S-VD', 'Marketing Manager', '2024-01-01', null, 'VNM', 'Active'],
            ['Chuyên viên sáng tạo nội dung', 'Content Creator', 'Tiếp thị', 'MKT', '08', 'S-CO', 'MKT-JD-08.S-CO', 'Marketing Manager', '2024-01-01', null, 'VNM', 'Active'],
            ['Chuyên viên tối ưu hóa công cụ tìm kiếm', 'SEO specialist', 'Tiếp thị', 'MKT', '09', 'S-SE', 'MKT-JD-09.S-SE', 'Marketing Manager', '2024-01-01', null, 'VNM', 'Active'],
            ['Trưởng nhóm Nội dung & Mạng xã hội', 'Senior Content & Social Lead', 'Tiếp thị', 'MKT', '10', 'L-SO', 'MKT-JD-10.L-SO', 'Marketing Manager', '2026-10-01', null, 'VNM', 'Active'],
            ['Trưởng phòng nghiên cứu và phát triển sản phẩm', 'R&D Manager', 'Nghiên cứu và phát triển sản phẩm', 'R&D', '01', 'M', 'R&D-JD-01.M', 'COO', '2024-01-01', null, 'VNM', 'Active'],
            ['Nhân viên nghiên cứu và phát triển sản phẩm', 'R&D Specialist', 'Nghiên cứu và phát triển sản phẩm', 'R&D', '02', 'S', 'R&D-JD-02.S', 'R&D Manager', '2024-01-01', null, 'VNM', 'Active'],
            ['Quản lý kho', 'Warehouse Manager', 'Kho vận', 'WHD', '01', 'M', 'WHD-JD-01.M', 'CEO', '2005-07-01', null, 'USA', 'Active'],
            ['Giám sát kho', 'Warehouse Supervisor', 'Kho vận', 'WHD', '02', 'L', 'WHD-JD-02.L', 'Warehouse Manager', '2005-07-01', null, 'USA', 'Active'],
            ['Nhân viên kho', 'Warehouse Staff', 'Kho vận', 'WHD', '03', 'S', 'WHD-JD-03.S', 'Warehouse Supervisor', '2005-07-01', null, 'USA', 'Active'],
            ['Chuyên viên kĩ thuật sản phẩm', 'Technical Specialist', 'Kho vận', 'WHD', '04', 'S', 'WHD-JD-04.S', 'Warehouse Manager', '2005-07-01', null, 'USA', 'Active'],
            ['Lập trình viên', 'Full-stack Developer', 'Hỗ trợ kĩ thuật', 'TSD', '01', 'S-IT', 'TSD-JD-01.S-IT', 'COO', '2005-07-01', null, 'VNM', 'Active'],
            ['Chuyên viên phân tích', 'Senior Data Analyst', 'Hỗ trợ kĩ thuật', 'TSD', '02', 'S-DA', 'TSD-JD-02.S-DA', 'COO', '2026-01-01', null, 'VNM', 'Active'],
            ['Trưởng bộ phận IT', 'IT Manager', 'Hỗ trợ kĩ thuật', 'TSD', '03', 'M-IT', 'TSD-JD-03.M-IT', 'COO', '2027-02-01', null, 'VNM', 'Active'],
            ['Chuyên viên tư vấn sản phẩm', 'Product Consultant', 'Tư vấn', 'CON', '01', 'S', 'CON-JD-01.S', 'CEO', '2005-07-01', null, 'USA', 'Active'],
        ];
    }

    /** Nhập danh mục vị trí mặc định (bỏ qua mã đã có). */
    public static function seedPositionCatalog(): void
    {
        $now = now();
        foreach (static::positionCatalogRows() as $r) {
            [$title, $titleEn, $department, $dept, $no, $level, $code, $report, $started, $ended, $country, $status] = $r;
            if (static::query()->where('position_code', $code)->exists()) {
                continue;
            }
            $isOpen = $status === 'Open';
            static::query()->insert([
                'id' => (string) str()->uuid(),
                'title' => $title,
                'title_en' => $titleEn,
                'department' => $department,
                'dept_code' => $dept,
                'position_no' => $no,
                'level_code' => $level,
                'position_code' => $code,
                'report_to' => $report,
                'started_on' => $started,
                'ended_on' => $ended,
                'country' => $country,
                'position_status' => $status,
                'is_open' => $isOpen,
                'headcount' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    /** Ghép mã vị trí và đồng bộ is_open theo trạng thái danh mục. */
    public function syncPositionCatalog(): void
    {
        if (! $this->position_code && $this->dept_code && $this->position_no !== null && $this->position_no !== ''
            && $this->level_code) {
            $no = str_pad(preg_replace('/\D/', '', (string) $this->position_no), 2, '0', STR_PAD_LEFT);
            $this->position_code = "{$this->dept_code}-JD-{$no}.{$this->level_code}";
        }

        if ($this->position_status) {
            $this->is_open = $this->position_status === 'Open';
        }
    }

    public function candidates(): HasMany
    {
        return $this->hasMany(Candidate::class, 'job_id');
    }
}