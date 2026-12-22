import DashboardLayout from '@/Themes/Modern/Layouts/DashboardLayout';
import WhatsappSettings from '@/Components/Settings/WhatsappSettings';

export default function Whatsapp(props) {
    return <WhatsappSettings {...props} />;
}

Whatsapp.layout = (page) => <DashboardLayout children={page} />;
